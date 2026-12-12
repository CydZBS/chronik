<main class="login">
  <h1 class="wordmark">Chronik</h1>
  <?php if (!empty($error)): ?><p class="error" role="alert"><?= $e($error) ?></p><?php endif; ?>
  <form method="post" action="/login">
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
    <label>Identifiant <input name="user" autocomplete="username" required autofocus></label>
    <label>Mot de passe <input name="password" type="password" autocomplete="current-password" required></label>
    <button>Se connecter</button>
  </form>
</main>
