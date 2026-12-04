<?php
return [
    'supabase' => [
        // Supabase > Project Settings > API. A chave é SECRETA: só neste arquivo (fora do Git) ou no .env.
        'url' => 'https://SEU_REF.supabase.co',
        'key' => 'sb_secret_COLE_AQUI',
    ],
    // LEGADO (transição): preencha só se ainda usar os módulos não migrados.
    'db' => [
        'legacy' => false, // mude para true junto com o dsn/usuário/senha abaixo
        // Supabase > Connect > "Session pooler" (funciona em IPv4).
        'dsn' => 'pgsql:host=aws-0-sa-east-1.pooler.supabase.com;port=5432;dbname=postgres;sslmode=require',
        'user' => 'postgres.SEU_PROJECT_REF',
        'pass' => 'SENHA_DO_BANCO_DEFINIDA_NO_SUPABASE',
    ],
    'base' => 'http://localhost/fluxon_projeto-main/index.php',
    'google' => ['id' => '', 'secret' => ''],
    'smtp' => [
        'host' => 'smtp.gmail.com',
        'port' => 587,
        'user' => '',
        'pass' => '',
        'secure' => 'tls',
    ],
    'from' => '',
];
