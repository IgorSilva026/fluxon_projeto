<?php
session_start([
    'use_strict_mode' => 1,
    'cookie_httponly' => true,
    'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'cookie_samesite' => 'Lax',
]);
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
$C = require __DIR__ . '/config.php';
$measureLoad = ($_GET['medir'] ?? '') === '1'
    && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true)
    && isset($_SESSION['uid'])
    && in_array($_GET['p'] ?? '', ['faq', 'painel'], true)
    && $_SERVER['REQUEST_METHOD'] === 'GET';
function recordLoadTime(string $metric, int $start): void
{
    global $measureLoad;
    if ($measureLoad) {
        $duration = number_format((hrtime(true) - $start) / 1000000, 3, '.', '');
        header("Server-Timing: {$metric};dur={$duration}", false);
    }
}
$connectionStart = hrtime(true);
require_once __DIR__ . '/app/services/SupabaseClient.php';
// Acesso a dados pela API REST do Supabase (chave secreta, só no servidor).
$sb = new SupabaseClient($C['supabase']['url'], $C['supabase']['key']);
// LEGADO (transição): PDO só para os módulos ainda não migrados para a API.
$db = null;
if (!empty($C['db']['legacy'])) {
    $db = new PDO($C['db']['dsn'], $C['db']['user'], $C['db']['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}
recordLoadTime('conexao', $connectionStart);
// Falhas da API/banco não vazam detalhes ao usuário; ficam só no log do servidor.
set_exception_handler(function (Throwable $ex) {
    error_log(
        'Fluxon: ' . get_class($ex) . ' ' . ($ex instanceof SupabaseException
            ? $ex->logLine()
            : $ex->getMessage() . ' em ' . basename($ex->getFile()) . ':' . $ex->getLine()),
    );
    http_response_code(503);
    card('Serviço indisponível', '<p class="err">Não foi possível concluir agora. Tente novamente em instantes.</p>');
});
$p = is_string($_GET['p'] ?? null) ? $_GET['p'] : 'splash';
$err = '';
$POST = $_SERVER['REQUEST_METHOD'] === 'POST';

function e($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}
function go($p)
{
    global $C;
    header("Location: {$C['base']}?p=$p");
    exit();
}
function flash($k, $m)
{
    $_SESSION[$k] = $m;
}
function csrf()
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
}
function chk()
{
    $expected = $_SESSION['csrf'] ?? '';
    $provided = $_POST['csrf'] ?? null;
    if (!is_string($provided) || $expected === '' || !hash_equals($expected, $provided)) {
        http_response_code(403);
        die('CSRF inválido');
    }
}
function forte($s)
{
    return preg_match(
        '/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^\w\s]).{8,}$/',
        $s,
    );
}
function f($n, $l, $t = 'text', $v = '')
{
    return "<label>$l<input name=\"$n\" type=\"$t\" value=\"" .
        e($v) .
        "\" required></label>";
}
function form($in, $btn)
{
    return '<form method="post"><input type="hidden" name="csrf" value="' .
        csrf() .
        '">' .
        $in .
        "<button class=\"btn\">$btn</button></form>";
}

require_once __DIR__ . '/app/services/EmailTemplate.php';

function enviar($to, $sub, $body, $replyTo = null)
{
    global $C;
    try {
        if (!is_file(__DIR__ . '/vendor/autoload.php')) {
            throw new RuntimeException('Dependências ausentes');
        }
        require_once __DIR__ . '/vendor/autoload.php';
        $m = new \PHPMailer\PHPMailer\PHPMailer(true);
        $m->isSMTP();
        $m->Host = $C['smtp']['host'];
        $m->Port = $C['smtp']['port'];
        $m->SMTPAuth = true;
        $m->Username = $C['smtp']['user'];
        $m->Password = $C['smtp']['pass'];
        $m->SMTPSecure = $C['smtp']['secure'];
        $m->Timeout = 15;
        $m->CharSet = 'UTF-8';
        $m->setFrom($C['from'], 'Fluxon Analytics');
        $m->addAddress($to);
        $m->Subject = $sub;
        if ($replyTo !== null) $m->addReplyTo($replyTo);
        if (is_array($body)) {
            $m->isHTML(true);
            $m->Body = $body['html'];
            $m->AltBody = $body['text'];
        } else {
            $m->Body = $body;
        }
        return $m->send();
    } catch (Throwable $e) {
        error_log(
            'Fluxon: falha no envio SMTP. Verifique a configuração do serviço.',
        );
        return false;
    }
}
function token($uid, $tipo, $cod)
{
    global $sb;
    $sb->rpc('fluxon_criar_token', [
        'p_user_id' => (int) $uid,
        'p_tipo' => $tipo,
        'p_hash' => hash('sha256', $cod),
        'p_minutos' => $tipo === 'reset' ? 60 : 10,
    ]);
}
// 2º nível: código de 6 dígitos por e-mail, válido por 10 min, máx. 5 tentativas
function inicia2fa($uid)
{
    global $sb;
    $u = $sb->select('users', [
        'select' => 'email',
        'id' => SupabaseClient::eq($uid),
        'limit' => 1,
    ])[0] ?? null;
    if (!$u) {
        unset($_SESSION['pre']);
        flash('err', 'Conta não encontrada.');
        go('login');
    }
    $cod = (string) random_int(100000, 999999);
    token($uid, '2fa', $cod);
    if (
        !enviar(
            $u['email'],
            'Seu código de verificação Fluxon',
            EmailTemplate::security('access', $cod),
        )
    ) {
        $sb->update('tokens', [
            'user_id' => SupabaseClient::eq($uid),
            'tipo' => SupabaseClient::eq('2fa'),
        ], ['usado' => 1]);
        unset($_SESSION['pre']);
        flash(
            'err',
            'Não foi possível enviar o código. Tente novamente mais tarde.',
        );
        go('login');
    }
    $_SESSION['pre'] = $uid;
    go('2fa');
}
// Módulos ainda em PDO: sem DB_* configurado, avisa em vez de dar erro fatal.
function legado()
{
    global $db;
    if ($db === null) {
        http_response_code(503);
        card('Módulo em migração', '<p class="err">Esta área ainda não foi migrada para a API do Supabase.</p>');
    }
}
function http($url, $post = null, $auth = null)
{
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 10]);
    if ($post) {
        curl_setopt($c, CURLOPT_POST, 1);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    if ($auth) {
        curl_setopt($c, CURLOPT_HTTPHEADER, ["Authorization: Bearer $auth"]);
    }
    $body = curl_exec($c);
    $status = curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    if ($body === false || $status < 200 || $status >= 300) {
        return [];
    }
    $data = json_decode($body, true);
    return is_array($data) ? $data : [];
}
function view($t, $b)
{
    global $C, $err, $p;
    $x = '';
    foreach (['ok', 'err'] as $k) {
        if (!empty($_SESSION[$k])) {
            $x .= "<p class=\"$k\">" . e($_SESSION[$k]) . '</p>';
            unset($_SESSION[$k]);
        }
    }
    if ($err) {
        $x .= '<p class="err">' . e($err) . '</p>';
    }
    $wide = in_array(
        $p,
        [
            'seguranca',
            'suporte',
            'faq',
            'sobre',
            'avaliacao',
            'acessibilidade',
            'excluir-conta',
            'painel', 'cadastros', 'extrato', 'movimentacao', 'perfil',
        ],
        true,
    );
    $styles = ['style', 'layout', 'password', 'accessibility'];
    if (in_array($p, ['suporte', 'faq', 'sobre'], true)) {
        $styles[] = 'support';
    }
    if ($p === 'avaliacao') {
        $styles[] = 'reviews';
    }
    if (in_array($p, ['painel', 'cadastros', 'extrato', 'movimentacao'], true)) {
        $styles[] = 'finance';
    }
    if (in_array($p, ['painel', 'cadastros', 'extrato', 'movimentacao', 'perfil', 'avaliacao', 'suporte', 'faq', 'sobre'], true)) {
        $styles[] = 'dashboard';
    }
    if ($p === 'perfil') {
        $styles[] = 'profile-dashboard';
    }
    require __DIR__ . '/app/views/layout.php';
    exit();
}
function card($t, $in)
{
    global $err;
    return view(
        $t,
        '<div class="card"><div class="logo">Fluxon<span>Analytics</span></div><h1>' .
            e($t) .
            '</h1>' .
            $in .
            '</div>',
    );
}

// Telas de autenticação ficam em html/*.html. O PHP só injeta CSRF, valores
// digitados e o botão Google (quando configurado) e entrega pelo layout comum.
function tela($nome, array $valores = [])
{
    global $C;
    $arq = __DIR__ . '/html/' . $nome . '.html';
    $html = is_file($arq) ? file_get_contents($arq) : false;
    if ($html === false || !preg_match('~<body[^>]*>(.*)</body>~s', $html, $m)) {
        error_log("Fluxon: template html/$nome.html ausente ou inválido.");
        http_response_code(500);
        exit('Tela indisponível.');
    }
    $titulo = 'Fluxon';
    if (preg_match('~<title>(.*?)</title>~s', $html, $t)) {
        $titulo = trim(
            html_entity_decode(
                preg_replace('~\s*·\s*Fluxon Analytics$~u', '', $t[1]),
                ENT_QUOTES,
                'UTF-8',
            ),
        );
    }
    $corpo = preg_replace_callback(
        '~\{\{(csrf|valor:[a-z0-9_]+|google:[^}]+)\}\}~i',
        function ($x) use ($valores, $C) {
            $k = $x[1];
            if ($k === 'csrf') {
                return csrf();
            }
            if (str_starts_with($k, 'valor:')) {
                return e($valores[substr($k, 6)] ?? '');
            }
            return $C['google']['id']
                ? '<div class="divisor">ou</div><a class="btn sec" href="?p=google">' .
                        e(substr($k, 7)) .
                        '</a>'
                : '';
        },
        $m[1],
    );
    return view($titulo, $corpo);
}

if ($p === 'excluir-conta') {
    legado();
    require __DIR__ . '/app/controllers/delete_account.php';
    exit();
}

if (in_array($p, ['perfil', 'foto'], true)) {
    legado();
    require __DIR__ . '/app/controllers/profile.php';
}

$modulos = [
    'painel' => 'finance.php',
    'cadastros' => 'finance.php',
    'extrato' => 'finance.php',
    'movimentacao' => 'finance.php',
    'seguranca' => 'security.php',
    'suporte' => 'support.php',
    'faq' => 'support.php',
    'sobre' => 'support.php',
    'avaliacao' => 'reviews.php',
    'acessibilidade' => 'accessibility.php',
];

if (isset($modulos[$p])) {
    legado();
    require __DIR__ . '/app/controllers/' . $modulos[$p];
    exit();
}
switch ($p) {
    case 'splash':
        tela('index');

    case 'inicio':
        tela('inicio');

    case 'cadastro':
        if ($POST) {
            chk();
            $n = trim($_POST['nome']);
            $m = strtolower(trim($_POST['email']));
            $s = $_POST['senha'];
            if (!$n || !filter_var($m, FILTER_VALIDATE_EMAIL)) {
                $err = 'Dados inválidos.';
            } elseif (!forte($s)) {
                $err =
                    'Senha fraca: mínimo 8 caracteres com maiúscula, minúscula, número e símbolo.';
            } elseif ($s !== $_POST['senha2']) {
                $err = 'As senhas não coincidem.';
            } else {
                try {
                    $novo = $sb->insert('users', [
                        'nome' => $n,
                        'email' => $m,
                        'senha_hash' => password_hash($s, PASSWORD_DEFAULT),
                    ]);
                } catch (SupabaseException $ex) {
                    if ($ex->pgCode() !== '23505') { // 23505 = e-mail já existe (UNIQUE)
                        throw $ex;
                    }
                    $novo = null;
                    $err = 'E-mail já cadastrado.';
                }
                if ($novo) {
                    flash(
                        'ok',
                        'Cadastro recebido. Confirme seu e-mail para concluir o acesso.',
                    );
                    inicia2fa((int) $novo[0]['id']);
                }
            }
        }
        tela('cadastro', [
            'nome' => $_POST['nome'] ?? '',
            'email' => $_POST['email'] ?? '',
        ]);

    case 'login':
        if ($POST) {
            chk();
            $m = strtolower(trim($_POST['email']));
            $u = $sb->select('users', [
                'select' => 'id,senha_hash,bloqueado_ate',
                'email' => SupabaseClient::eq($m),
                'limit' => 1,
            ])[0] ?? null;
            if (
                $u &&
                $u['bloqueado_ate'] &&
                strtotime($u['bloqueado_ate']) > time()
            ) {
                $err = 'Conta bloqueada por 15 min após várias tentativas.';
            } elseif (
                !$u ||
                !$u['senha_hash'] ||
                !password_verify($_POST['senha'], $u['senha_hash'])
            ) {
                if ($u) {
                    $sb->rpc('fluxon_registrar_falha_login', [
                        'p_user_id' => (int) $u['id'],
                    ]);
                }
                $err = 'E-mail ou senha incorretos.';
            } else {
                $sb->update('users', ['id' => SupabaseClient::eq($u['id'])], [
                    'tentativas' => 0,
                    'bloqueado_ate' => null,
                ]);
                inicia2fa((int) $u['id']);
            }
        }
        tela('login');

    case '2fa':
        $uid = $_SESSION['pre'] ?? 0;
        if (!$uid) {
            go('login');
        }
        if ($POST) {
            chk();
            // Confere o código, conta a tentativa e consome o token numa transação só (RPC).
            $r = $sb->rpc('fluxon_validar_2fa', [
                'p_user_id' => (int) $uid,
                'p_hash' => hash('sha256', trim($_POST['cod'] ?? '')),
            ]);
            if (is_array($r) && ($r['ok'] ?? false) === true) {
                session_regenerate_id(true);
                unset($_SESSION['pre']);
                $_SESSION['uid'] = (int) $uid;
                $_SESSION['versao_sessao'] = (int) $r['versao_sessao'];
                go('painel');
            }
            $err = 'Código inválido ou expirado.';
        }
        tela('verificacao');

    case 'recuperar':
        if ($POST) {
            chk();
            $u = $sb->select('users', [
                'select' => 'id,email',
                'email' => SupabaseClient::eq(strtolower(trim($_POST['email']))),
                'limit' => 1,
            ])[0] ?? null;
            if ($u) {
                $pode = $sb->rpc('fluxon_limitar_reset', [
                    'p_user_id' => (int) $u['id'],
                ]);
                if ($pode === true) {
                    $tk = bin2hex(random_bytes(32));
                    token($u['id'], 'reset', $tk);
                    if (!enviar(
                        $u['email'],
                        'Recuperação de senha Fluxon',
                        EmailTemplate::security('reset', $C['base'] . '?p=redefinir&t=' . $tk),
                    )) {
                        $sb->update('tokens', [
                            'user_id' => SupabaseClient::eq($u['id']),
                            'tipo' => SupabaseClient::eq('reset'),
                            'hash' => SupabaseClient::eq(hash('sha256', $tk)),
                        ], ['usado' => 1]);
                    }
                }
            }
            flash('ok', 'Se o e-mail existir, enviamos o link de recuperação.');
            go('recuperar');
        }
        tela('recuperar');

    case 'redefinir':
        $tk = $_GET['t'] ?? '';
        $hashTk = hash('sha256', is_string($tk) ? $tk : '');
        $valido = $sb->rpc('fluxon_token_reset_valido', ['p_hash' => $hashTk]);
        if (!is_int($valido)) {
            flash('err', 'Link inválido ou expirado.');
            go('recuperar');
        }
        if ($POST) {
            chk();
            if (!forte($_POST['senha'])) {
                $err =
                    'Senha fraca: mínimo 8 caracteres com maiúscula, minúscula, número e símbolo.';
            } elseif ($_POST['senha'] !== $_POST['senha2']) {
                $err = 'As senhas não coincidem.';
            } else {
                // Consome o token e troca a senha de forma atômica (RPC).
                $feito = $sb->rpc('fluxon_redefinir_senha', [
                    'p_hash' => $hashTk,
                    'p_senha_hash' => password_hash($_POST['senha'], PASSWORD_DEFAULT),
                ]);
                if ($feito !== true) {
                    flash('err', 'Link inválido ou expirado.');
                    go('recuperar');
                }
                unset(
                    $_SESSION['pre'],
                    $_SESSION['uid'],
                    $_SESSION['versao_sessao'],
                );
                flash('ok', 'Senha alterada! Faça login.');
                go('login');
            }
        }
        tela('redefinir');

    case 'google':
        if (!$C['google']['id']) {
            go('login');
        }
        $_SESSION['st'] = bin2hex(random_bytes(16));
        header(
            'Location: https://accounts.google.com/o/oauth2/v2/auth?' .
                http_build_query([
                    'client_id' => $C['google']['id'],
                    'redirect_uri' => $C['base'] . '?p=gcb',
                    'response_type' => 'code',
                    'scope' => 'openid email profile',
                    'state' => $_SESSION['st'],
                ]),
        );
        exit();

    case 'gcb':
        if (
            empty($_SESSION['st']) ||
            !hash_equals($_SESSION['st'], $_GET['state'] ?? '') ||
            empty($_GET['code'])
        ) {
            go('login');
        }
        unset($_SESSION['st']);
        $tok = http('https://oauth2.googleapis.com/token', [
            'code' => $_GET['code'],
            'client_id' => $C['google']['id'],
            'client_secret' => $C['google']['secret'],
            'redirect_uri' => $C['base'] . '?p=gcb',
            'grant_type' => 'authorization_code',
        ]);
        $i = http(
            'https://openidconnect.googleapis.com/v1/userinfo',
            null,
            $tok['access_token'] ?? '',
        );
        if (
            empty($i['sub']) ||
            empty($i['email']) ||
            ($i['email_verified'] ?? false) !== true
        ) {
            flash('err', 'Falha no login com Google.');
            go('login');
        }
        $u = $sb->select('users', [
            'select' => 'id',
            'email' => SupabaseClient::eq(strtolower($i['email'])),
            'limit' => 1,
        ])[0] ?? null;
        if ($u) {
            $sb->update('users', ['id' => SupabaseClient::eq($u['id'])], [
                'google_id' => $i['sub'],
            ]);
        } else {
            try {
                $novo = $sb->insert('users', [
                    'nome' => $i['name'] ?? 'Usuário',
                    'email' => strtolower($i['email']),
                    'google_id' => $i['sub'],
                ]);
            } catch (SupabaseException $ex) {
                if ($ex->pgCode() !== '23505') {
                    throw $ex;
                }
                flash('err', 'Falha no login com Google. Tente novamente.');
                go('login');
            }
            $u = ['id' => (int) $novo[0]['id']];
        }
        inicia2fa((int) $u['id']);

    default:
        go('splash');
}
