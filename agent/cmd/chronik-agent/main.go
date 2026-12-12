// Command chronik-agent measures keyboard and mouse activity on a Windows PC.
package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"io/fs"
	"log"
	"os"
	"os/signal"
	"path/filepath"
	"runtime"
	"strings"
	"time"

	"github.com/CydZBS/chronik/agent/internal/chrome"
	"github.com/CydZBS/chronik/agent/internal/config"
	"github.com/CydZBS/chronik/agent/internal/core"
	"github.com/CydZBS/chronik/agent/internal/diag"
	"github.com/CydZBS/chronik/agent/internal/journal"
	"github.com/CydZBS/chronik/agent/internal/platform"
	"github.com/CydZBS/chronik/agent/internal/probe"
	"github.com/CydZBS/chronik/agent/internal/run"
	"github.com/CydZBS/chronik/agent/internal/upload"
)

const (
	sampleEvery = 5 * time.Second
	uploadEvery = time.Minute
	maxLogBytes = 1 << 20
	exeName     = "chronik-agent.exe"

	renameAttempts = 20
	renameDelay    = 500 * time.Millisecond
	importBatch    = 1000
)

var version = "dev"

func main() {
	runtime.LockOSThread()
	if len(os.Args) < 2 {
		platform.AttachConsole()
		fmt.Fprintln(os.Stderr, "usage: chronik-agent run|install|uninstall|replay|import-trace|diag|version")
		os.Exit(2)
	}
	if os.Args[1] != "run" {
		platform.AttachConsole()
	}
	var err error
	switch os.Args[1] {
	case "run":
		err = runAgent()
	case "install":
		err = install(os.Args[2:])
	case "uninstall":
		err = uninstall()
	case "replay":
		err = replay(os.Args[2:])
	case "import-trace":
		err = importTrace(os.Args[2:])
	case "diag":
		err = runDiag(os.Args[2:])
	case "version":
		fmt.Println(version)
	default:
		err = fmt.Errorf("unknown command %q", os.Args[1])
	}
	if err != nil {
		fmt.Fprintln(os.Stderr, "chronik-agent:", err)
		os.Exit(1)
	}
}

func runAgent() error {
	first, err := platform.SingleInstance()
	if err != nil {
		return err
	}
	if !first {
		return nil
	}
	dir, err := config.Dir()
	if err != nil {
		return err
	}
	logger, closeLog, err := openLog(dir)
	if err != nil {
		return err
	}
	defer closeLog()
	cfg, err := config.Load(dir)
	if err != nil {
		logger.Print(err)
		return err
	}
	j, err := journal.Open(dir)
	if err != nil {
		logger.Print(err)
		return err
	}
	p, err := probe.New(probe.Options{})
	if err != nil {
		logger.Print(err)
		return err
	}
	logger.Printf("started, version %s", version)

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt)
	defer stop()
	client := &upload.Client{URL: cfg.URL, Token: cfg.Token, Version: version}
	alive := &run.Alive{}
	go run.Uploader(ctx, j, client, alive, uploadEvery, logger)
	run.Sampler(ctx, p, j, alive, sampleEvery, logger)
	return nil
}

// openLog starts over past maxLogBytes. The log holds no title and no token.
func openLog(dir string) (*log.Logger, func(), error) {
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return nil, nil, err
	}
	path := filepath.Join(dir, "agent.log")
	flags := os.O_CREATE | os.O_APPEND | os.O_WRONLY
	if info, err := os.Stat(path); err == nil && info.Size() > maxLogBytes {
		flags |= os.O_TRUNC
	}
	file, err := os.OpenFile(path, flags, 0o600)
	if err != nil {
		return nil, nil, err
	}
	return log.New(file, "", log.LstdFlags), func() { file.Close() }, nil
}

// install copies the agent to its data directory and starts it at each logon.
// It also serves as the update: an existing configuration is kept.
func install(args []string) error {
	flags := flag.NewFlagSet("install", flag.ContinueOnError)
	serverURL := flags.String("url", "", "server address, https://...; kept from the configuration when empty")
	if err := flags.Parse(args); err != nil {
		return err
	}
	source, err := os.Executable()
	if err != nil {
		return err
	}
	dir, err := config.Dir()
	if err != nil {
		return err
	}
	host, err := os.Hostname()
	if err != nil {
		return err
	}
	tokenFile := filepath.Join(filepath.Dir(source), "chronik-token-"+host+".txt")
	cfg, err := installConfig(dir, tokenFile, *serverURL)
	if err != nil {
		return err
	}

	// Checked first: a refused token must leave a running agent untouched.
	client := &upload.Client{URL: cfg.URL, Token: cfg.Token, Version: version}
	ctx, cancel := context.WithTimeout(context.Background(), time.Minute)
	defer cancel()
	if _, err := client.Send(ctx, nil, []int64{time.Now().UnixMilli()}); err != nil {
		return fmt.Errorf("le serveur ne répond pas comme prévu, rien n'a changé : %w", err)
	}

	if err := platform.StopOthers(); err != nil {
		return err
	}
	target := filepath.Join(dir, exeName)
	if err := copyFile(source, target); err != nil {
		// The previous agent keeps measuring until the next attempt.
		_ = platform.StartDetached(target, "run")
		return err
	}
	if err := config.Save(dir, cfg); err != nil {
		return err
	}
	// From here the token lives in the configuration: a later failure needs no copy of it.
	if err := os.Remove(tokenFile); err != nil && !errors.Is(err, fs.ErrNotExist) {
		fmt.Println("Fichier de jeton à supprimer à la main :", tokenFile)
	}
	if err := platform.EnableAutostart(target); err != nil {
		return err
	}
	if err := platform.StartDetached(target, "run"); err != nil {
		return err
	}
	fmt.Println("Chronik est installé dans", dir)
	fmt.Println("Il démarre à chaque ouverture de session. Les chiffres arrivent sur", cfg.URL, "sous 2 minutes.")
	return nil
}

// installConfig builds the configuration to install. A token file replaces the
// token; serverURL, when given, replaces the address. What is missing comes
// from the configuration already in place.
func installConfig(dir, tokenFile, serverURL string) (config.Config, error) {
	serverURL = config.CleanURL(serverURL)
	current, loadErr := config.Load(dir)
	data, err := os.ReadFile(tokenFile)
	if errors.Is(err, fs.ErrNotExist) {
		if loadErr != nil {
			return current, fmt.Errorf("jeton introuvable : %s", tokenFile)
		}
		if serverURL != "" {
			current.URL = serverURL
		}
		return current, current.Check()
	}
	if err != nil {
		return config.Config{}, err
	}
	if serverURL == "" && loadErr == nil {
		serverURL = current.URL
	}
	if serverURL == "" {
		return config.Config{}, errors.New("adresse du serveur manquante : relancez installer.bat et indiquez-la")
	}
	cfg := config.Config{URL: serverURL, Token: strings.TrimSpace(string(data))}
	return cfg, cfg.Check()
}

func copyFile(source, target string) error {
	if filepath.Clean(source) == filepath.Clean(target) {
		return nil
	}
	data, err := os.ReadFile(source)
	if err != nil {
		return err
	}
	if err := os.MkdirAll(filepath.Dir(target), 0o700); err != nil {
		return err
	}
	tmp := target + ".tmp"
	if err := os.WriteFile(tmp, data, 0o700); err != nil {
		return err
	}
	// Windows keeps the file of a killed process locked for a moment.
	for attempt := 0; ; attempt++ {
		err = os.Rename(tmp, target)
		if err == nil || attempt == renameAttempts {
			return err
		}
		time.Sleep(renameDelay)
	}
}

// uninstall stops the agent. The journal and the configuration stay in place.
func uninstall() error {
	if err := platform.DisableAutostart(); err != nil {
		return err
	}
	if err := platform.StopOthers(); err != nil {
		return err
	}
	fmt.Println("Chronik est arrêté et ne démarrera plus. Le journal reste sur ce PC.")
	return nil
}

// replay sends the journal again. The server ignores what it already has, so
// this rebuilds a lost database and changes nothing otherwise.
func replay(args []string) error {
	flags := flag.NewFlagSet("replay", flag.ContinueOnError)
	since := flags.String("since", "2026-01-01", "first day to send, YYYY-MM-DD")
	if err := flags.Parse(args); err != nil {
		return err
	}
	from, err := time.Parse("2006-01-02", *since)
	if err != nil {
		return err
	}
	dir, cfg, err := loadConfig()
	if err != nil {
		return err
	}
	j, err := journal.Open(dir)
	if err != nil {
		return err
	}
	client := &upload.Client{URL: cfg.URL, Token: cfg.Token, Version: version}
	accepted, duplicates := 0, 0
	err = j.Since(from, func(spans []core.Span) error {
		res, err := client.Send(context.Background(), spans, nil)
		accepted += res.Accepted
		duplicates += res.Duplicates
		return err
	})
	fmt.Printf("%d plages nouvelles, %d déjà présentes.\n", accepted, duplicates)
	return err
}

// importTrace runs a diag trace through the same code as the live agent and
// sends the result. The journal and its cursor stay untouched: they belong to
// the running agent, and the trace remains the source of these spans.
func importTrace(args []string) error {
	if len(args) != 1 {
		return errors.New("usage: chronik-agent import-trace <trace.jsonl>")
	}
	file, err := os.Open(args[0])
	if err != nil {
		return err
	}
	defer file.Close()
	spans, err := diag.Spans(file)
	if err != nil {
		return err
	}
	_, cfg, err := loadConfig()
	if err != nil {
		return err
	}
	client := &upload.Client{URL: cfg.URL, Token: cfg.Token, Version: version}
	accepted, duplicates := 0, 0
	for len(spans) > 0 {
		size := min(len(spans), importBatch)
		res, err := client.Send(context.Background(), spans[:size], nil)
		if err != nil {
			return err
		}
		accepted += res.Accepted
		duplicates += res.Duplicates
		spans = spans[size:]
	}
	fmt.Printf("%d plages nouvelles, %d déjà présentes.\n", accepted, duplicates)
	return nil
}

func loadConfig() (string, config.Config, error) {
	dir, err := config.Dir()
	if err != nil {
		return "", config.Config{}, err
	}
	cfg, err := config.Load(dir)
	return dir, cfg, err
}

func runDiag(args []string) error {
	flags := flag.NewFlagSet("diag", flag.ContinueOnError)
	minutes := flags.Int("minutes", 30, "recording length")
	interval := flags.Duration("interval", 2*time.Second, "sampling interval")
	out := flags.String("out", "", "trace file, next to the executable by default")
	if err := flags.Parse(args); err != nil {
		return err
	}

	profiles, err := loadProfiles()
	if err != nil {
		fmt.Println("Profils Chrome illisibles :", err)
	}
	for _, p := range profiles {
		fmt.Printf("Profil Chrome : dossier=%q nom=%q\n", p.Dir, p.Name)
	}

	p, err := probe.New(probe.Options{ProfileNames: chrome.Names(profiles)})
	if err != nil {
		return err
	}
	path, err := tracePath(*out)
	if err != nil {
		return err
	}
	file, err := os.OpenFile(path, os.O_CREATE|os.O_APPEND|os.O_WRONLY, 0o600)
	if err != nil {
		return err
	}
	defer file.Close()

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt)
	defer stop()
	ctx, cancel := context.WithTimeout(ctx, time.Duration(*minutes)*time.Minute)
	defer cancel()

	fmt.Printf("Enregistrement pendant %d min dans %s (Ctrl+C pour arrêter)\n", *minutes, path)
	n, err := diag.Run(ctx, diag.Config{
		Probe:    p,
		Interval: *interval,
		Trace:    file,
		Console:  os.Stdout,
	})
	fmt.Printf("%d relevés enregistrés.\n", n)
	return err
}

func loadProfiles() ([]chrome.Profile, error) {
	data, err := os.ReadFile(chrome.LocalStatePath())
	if err != nil {
		return nil, err
	}
	return chrome.ParseLocalState(data)
}

func tracePath(out string) (string, error) {
	if out != "" {
		return out, nil
	}
	exe, err := os.Executable()
	if err != nil {
		return "", err
	}
	host, err := os.Hostname()
	if err != nil {
		return "", err
	}
	return filepath.Join(filepath.Dir(exe), "chronik-diag-"+host+".jsonl"), nil
}
