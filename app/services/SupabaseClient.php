<?php

/** Erro devolvido pela API do Supabase (ou falha de rede). Nunca carrega a chave nem dados do usuário. */
final class SupabaseException extends RuntimeException
{
    public function __construct(
        string $message,
        private int $status = 0,
        private string $pgCode = '',
        private string $path = '',
    ) {
        parent::__construct($message, $status);
    }

    public function status(): int
    {
        return $this->status;
    }

    /** Código SQLSTATE do Postgres repassado pelo PostgREST (ex.: 23505 = valor duplicado). */
    public function pgCode(): string
    {
        return $this->pgCode;
    }

    public function logLine(): string
    {
        return sprintf('HTTP %d code=%s path=%s', $this->status, $this->pgCode, $this->path);
    }
}

/**
 * Cliente mínimo da API REST do Supabase (PostgREST) via cURL.
 * Usa a chave SECRETA (sb_secret_... ou service_role): só pode existir no servidor, nunca no navegador.
 */
final class SupabaseClient
{
    private string $url;

    public function __construct(string $url, private string $key, private int $timeout = 10)
    {
        $this->url = rtrim(trim($url), '/');
        $this->key = trim($key);
        $local = (bool) preg_match('~^http://(localhost|127\.0\.0\.1)(:\d+)?$~', $this->url);
        if ($this->key === '' || !($local || str_starts_with($this->url, 'https://'))) {
            throw new RuntimeException(
                'Supabase não configurado: defina SUPABASE_URL (https://SEU_REF.supabase.co) e SUPABASE_SECRET_KEY no .env.',
            );
        }
    }

    /** Filtro de igualdade: ['email' => SupabaseClient::eq($email)]. */
    public static function eq(string|int $value): string
    {
        return 'eq.' . $value;
    }

    /** SELECT. $query aceita 'select', 'limit', 'order' e filtros coluna => 'eq.valor'. */
    public function select(string $table, array $query = []): array
    {
        $data = $this->request('GET', $table, $query);
        return is_array($data) ? $data : [];
    }

    /** INSERT. Devolve a(s) linha(s) criada(s) (inclui o id gerado). */
    public function insert(string $table, array $row): array
    {
        $data = $this->request('POST', $table, [], $row, ['return=representation']);
        return is_array($data) ? $data : [];
    }

    /** INSERT ... ON CONFLICT. $ignore=true equivale a DO NOTHING; false, a DO UPDATE. */
    public function upsert(string $table, array $row, string $onConflict, bool $ignore = false): array
    {
        $prefer = ['return=representation', 'resolution=' . ($ignore ? 'ignore' : 'merge') . '-duplicates'];
        $data = $this->request('POST', $table, ['on_conflict' => $onConflict], $row, $prefer);
        return is_array($data) ? $data : [];
    }

    /** UPDATE. Os filtros são obrigatórios: sem eles o PostgREST recusa a operação. */
    public function update(string $table, array $filters, array $values): void
    {
        if (!$filters) {
            throw new InvalidArgumentException('update() exige ao menos um filtro.');
        }
        $this->request('PATCH', $table, $filters, $values, ['return=minimal']);
    }

    public function delete(string $table, array $filters): void
    {
        if (!$filters) {
            throw new InvalidArgumentException('delete() exige ao menos um filtro.');
        }
        $this->request('DELETE', $table, $filters, null, ['return=minimal']);
    }

    /** Chama uma função Postgres (schema public). Devolve o JSON decodificado (ou null). */
    public function rpc(string $function, array $args = []): mixed
    {
        return $this->request('POST', 'rpc/' . $function, [], (object) $args);
    }

    private function request(
        string $method,
        string $path,
        array $query = [],
        mixed $body = null,
        array $prefer = [],
    ): mixed {
        $url = $this->url . '/rest/v1/' . $path;
        if ($query) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = ['apikey: ' . $this->key, 'Accept: application/json', 'Content-Type: application/json'];
        if (str_starts_with($this->key, 'eyJ')) {
            $headers[] = 'Authorization: Bearer ' . $this->key; // chave legada (JWT)
        }
        if ($prefer) {
            $headers[] = 'Prefer: ' . implode(',', $prefer);
        }
        $c = curl_init($url);
        curl_setopt_array($c, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($body !== null) {
            curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        }
        $raw = curl_exec($c);
        $status = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($c);
        curl_close($c);

        if ($raw === false) {
            throw new SupabaseException('Falha de rede ao acessar a API.', 0, 'curl' . $errno, $path);
        }
        $data = $raw === '' ? null : json_decode($raw, true);
        if ($status >= 400) {
            $pg = is_array($data) && isset($data['code']) ? (string) $data['code'] : '';
            throw new SupabaseException('A API recusou a requisição.', $status, $pg, $path);
        }
        return $data;
    }
}
