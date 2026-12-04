# Supabase via API (chave secreta)

O PHP deixa de abrir conexão direta com o Postgres e passa a chamar a API REST do Supabase
(`https://SEU_REF.supabase.co/rest/v1/...`) com cURL, em `app/services/SupabaseClient.php`.

## Configurar
1. **Project Settings > API Keys**: copie a *Project URL* e a chave **secret** (`sb_secret_...`).
   Nunca use a `publishable`/`anon` aqui: o RLS bloqueia tudo para ela (e é o que queremos).
2. No `.env`: `SUPABASE_URL=https://SEU_REF.supabase.co` e `SUPABASE_SECRET_KEY=sb_secret_...`
3. **SQL Editor**: rode `database/schema.sql` (se ainda não rodou) e depois `database/migracao_api_auth.sql`
   (cria as funções `fluxon_*`; pode rodar de novo sem erro).
4. Teste: `php tests/conexao.php`.

## Status da migração
| Área | Situação |
|---|---|
| Cadastro, login (bloqueio), 2FA, recuperar/redefinir senha, Google | **Migrado** (API + RPC) |
| Perfil/foto, segurança, avaliação, suporte, exclusão de conta | Legado (PDO) |
| Financeiro (painel, cadastros, extrato, movimentação) | Legado (PDO) |

Enquanto houver módulos legados, mantenha `DB_*` no `.env` (isso ativa o PDO). Sem `DB_HOST`, essas
telas mostram "Módulo em migração". Quando todas forem migradas: remover `DB_*`, `pdo_pgsql` do
`composer.json` e `tests/conexao_legado.php`.

## Regras do `SupabaseClient`
- `select/insert/upsert/update/delete/rpc`; `update` e `delete` exigem filtro.
- Erros viram `SupabaseException` com `status()` e `pgCode()` (SQLSTATE; `23505` = duplicado).
- O `index.php` registra um handler: falha da API mostra "Serviço indisponível" e loga só status/código/rota
  (nunca a chave, nem e-mail ou outros dados).
- Tudo que precisa de transação, `FOR UPDATE` ou `now()` do servidor vira função SQL (`rpc`).
  Essas funções só podem ser executadas pela chave secreta (`REVOKE` de `anon`/`authenticated`).
