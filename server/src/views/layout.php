<!doctype html>
<html lang="fr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <meta name="theme-color" content="#ffd900">
  <title><?= $e($title) ?></title>
  <link rel="icon" href="/favicon.ico" sizes="32x32">
  <link rel="icon" href="<?= $e($asset('favicon.svg')) ?>" type="image/svg+xml">
  <link rel="stylesheet" href="<?= $e($asset('app.css')) ?>">
  <script src="<?= $e($asset('app.js')) ?>" defer></script>
</head>
<body>
<?= $content ?>
</body>
</html>
