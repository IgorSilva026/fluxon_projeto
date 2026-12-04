<?php
// Diagnóstico da API do Supabase. Uso (na raiz do projeto): php tests/conexao.php
// Não imprime a chave. Pode colar a saída para pedir ajuda.
$ok = fn($m) => print "[OK]    $m\n";
$aviso = fn($m) => print "[AVISO] $m\n";
$falhas = 0;
$erro = function ($m) use (&$falhas) {
    print "[ERRO]  $m\n";
    $falhas++;
};
$raiz = dirname(__DIR__);
print "== Diagnóstico da API Supabase (Fluxon) ==\n";

if (!extension_loaded('curl')) {
    $erro('A extensão curl NÃO está ativa. Ative "extension=curl" no php.ini e reinicie o Apache.');
    exit(1);
}
$ok('Extensão curl ativa (PHP ' . PHP_VERSION . ')');
is_file("$raiz/.env") ? $ok('Arquivo .env encontrado') : $aviso('Arquivo .env NÃO encontrado (copie .env.example para .env)');
if (is_file("$raiz/.env.txt")) {
    $erro('Existe .env.txt: o editor salvou com extensão errada. Renomeie para .env');
}

$C = require "$raiz/config.php";
$url = rtrim($C['supabase']['url'], '/');
$key = $C['supabase']['key'];
if ($url === '' || $key === '') {
    $erro('SUPABASE_URL e/ou SUPABASE_SECRET_KEY vazios no .env.');
    exit(1);
}
if (!preg_match('~^https://[a-z0-9]{20}\.supabase\.co$~i', $url)) {
    $aviso('SUPABASE_URL não parece "https://SEU_REF.supabase.co" (sem /rest/v1 no final).');
}
print '        url=' . $url . ' chave=' . strlen($key) . " caracteres\n";

// Chave errada é o erro mais comum: publishable/anon não lê nada (RLS) e não pode ficar no servidor como "secreta".
if (str_starts_with($key, 'sb_publishable_')) {
    $erro('Esta é a chave PUBLISHABLE. Use a SECRETA (sb_secret_...) em Project Settings > API Keys.');
}
if (str_starts_with($key, 'eyJ')) {
    $partes = explode('.', $key);
    $papel = json_decode((string) base64_decode(strtr($partes[1] ?? '', '-_', '+/')), true)['role'] ?? '?';
    $papel === 'service_role'
        ? $aviso('Chave legada service_role (JWT). Funciona, mas prefira a nova chave sb_secret_....')
        : $erro("Esta chave JWT tem o papel '$papel'. Use a service_role ou uma chave sb_secret_....");
}
if ($falhas) {
    print "\nCorrija os itens acima no .env e rode de novo.\n";
    exit(1);
}

require_once "$raiz/app/services/SupabaseClient.php";
$sb = new SupabaseClient($url, $key, 8);
$tenta = function (string $rotulo, callable $fn) use ($ok, $erro) {
    try {
        $fn();
        $ok($rotulo);
    } catch (SupabaseException $e) {
        $dica = match (true) {
            $e->status() === 0 => 'sem rede/DNS/TLS (curl ' . $e->pgCode() . '): confira a URL e a internet; no XAMPP/Windows, configure curl.cainfo no php.ini.',
            in_array($e->status(), [401, 403], true) => 'chave recusada ou sem permissão. Use a chave SECRETA e rode database/schema.sql e migracao_api_auth.sql.',
            $e->status() === 404 => 'tabela/função não existe: rode database/schema.sql e database/migracao_api_auth.sql no SQL Editor.',
            default => 'resposta da API inesperada.',
        };
        $erro("$rotulo -> " . $e->logLine() . "\n        $dica");
    }
};
$tenta('Leitura da tabela users', fn() => $sb->select('users', ['select' => 'id', 'limit' => 1]));
$tenta('Função fluxon_token_reset_valido', fn() => $sb->rpc('fluxon_token_reset_valido', ['p_hash' => str_repeat('0', 64)]));
$tenta('Função fluxon_limitar_reset', fn() => $sb->rpc('fluxon_limitar_reset', ['p_user_id' => 0]));
print $falhas ? "\nFalhas: $falhas\n" : "\nTudo certo: o PHP fala com o Supabase pela API.\n";
exit($falhas ? 1 : 0);
