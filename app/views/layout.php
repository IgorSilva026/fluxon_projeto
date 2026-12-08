<!doctype html>
<html lang="pt-br">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($t) ?> · Fluxon</title>
    <link rel="icon" type="image/x-icon" href="assets/icons/logo_sem_nome.ico?v=2">
    <?php if ($p === 'seguranca') $styles[] = 'dashboard'; ?>
    <?php foreach ($styles as $style): ?>
        <link rel="stylesheet" href="assets/css/<?= e($style) ?>.css">
    <?php endforeach; ?>
    <link rel="stylesheet" href="assets/css/compact.css">
    <?php if (in_array('dashboard', $styles, true)): ?>
    <link rel="stylesheet" href="assets/css/account-navigation.css?v=1">
    <?php endif; ?>
    <script src="assets/js/accessibility.js"></script>
</head>
<body class="<?= $wide ? 'fluxon-wide' : '' ?>">
    <?php if ($x): ?>
        <div class="col">
            <?= $x ?>
            <?= $b ?>
        </div>
    <?php else: ?>
        <?= $b ?>
    <?php endif; ?>
    <script src="assets/js/password.js" defer></script>
</body>
</html>
