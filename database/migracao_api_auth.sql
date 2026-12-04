-- Fluxon Analytics — funções chamadas pelo PHP via API REST do Supabase (rpc).
-- Rode no SQL Editor DEPOIS de database/schema.sql. Pode ser repetido sem erro.
-- Cada função faz numa única transação o que o PHP fazia com vários comandos SQL
-- (o REST não tem transação entre chamadas). Todas usam o relógio do servidor (now()).
-- No final, só a chave secreta (service_role) pode executá-las; anon/authenticated não.

-- Login: conta a falha e bloqueia por 15 min na 5ª seguida.
CREATE OR REPLACE FUNCTION public.fluxon_registrar_falha_login(p_user_id integer)
RETURNS void LANGUAGE sql SET search_path = '' AS $$
  UPDATE public.users
     SET tentativas = tentativas + 1,
         bloqueado_ate = CASE WHEN tentativas + 1 >= 5
                              THEN now() + interval '15 minutes' ELSE NULL END
   WHERE id = p_user_id;
$$;

-- Invalida o token anterior do mesmo tipo e grava o novo (guarda só o hash SHA-256).
CREATE OR REPLACE FUNCTION public.fluxon_criar_token(
  p_user_id integer, p_tipo text, p_hash text, p_minutos integer
) RETURNS void LANGUAGE plpgsql SET search_path = '' AS $$
BEGIN
  IF p_tipo NOT IN ('reset', '2fa') OR p_minutos NOT BETWEEN 1 AND 1440 THEN
    RAISE EXCEPTION 'parâmetros inválidos' USING ERRCODE = '22023';
  END IF;
  UPDATE public.tokens SET usado = 1 WHERE user_id = p_user_id AND tipo = p_tipo;
  INSERT INTO public.tokens (user_id, tipo, hash, expira)
  VALUES (p_user_id, p_tipo, p_hash, now() + make_interval(mins => p_minutos));
END $$;

-- 2º nível: confere o código (máx. 5 tentativas, 10 min). Devolve {"ok":bool,"versao_sessao":int|null}.
CREATE OR REPLACE FUNCTION public.fluxon_validar_2fa(p_user_id integer, p_hash text)
RETURNS jsonb LANGUAGE plpgsql SET search_path = '' AS $$
DECLARE
  t public.tokens%ROWTYPE;
  v integer;
BEGIN
  SELECT * INTO t FROM public.tokens
   WHERE user_id = p_user_id AND tipo = '2fa' AND usado = 0
     AND expira > now() AND tentativas < 5
   ORDER BY id DESC LIMIT 1
   FOR UPDATE;
  IF NOT FOUND THEN
    RETURN jsonb_build_object('ok', false, 'versao_sessao', NULL);
  END IF;
  UPDATE public.tokens SET tentativas = tentativas + 1 WHERE id = t.id;
  IF t.hash <> p_hash THEN
    RETURN jsonb_build_object('ok', false, 'versao_sessao', NULL);
  END IF;
  UPDATE public.tokens SET usado = 1 WHERE id = t.id;
  UPDATE public.users u
     SET email_verificado_em = COALESCE(u.email_verificado_em, now())
   WHERE u.id = p_user_id
   RETURNING u.versao_sessao INTO v;
  RETURN jsonb_build_object('ok', true, 'versao_sessao', v);
END $$;

-- Recuperação de senha: no máximo 1 pedido por minuto por usuário. true = pode enviar o e-mail.
CREATE OR REPLACE FUNCTION public.fluxon_limitar_reset(p_user_id integer)
RETURNS boolean LANGUAGE plpgsql SET search_path = '' AS $$
DECLARE n integer;
BEGIN
  UPDATE public.users SET ultimo_reset = now()
   WHERE id = p_user_id
     AND (ultimo_reset IS NULL OR ultimo_reset < now() - interval '60 seconds');
  GET DIAGNOSTICS n = ROW_COUNT;
  RETURN n = 1;
END $$;

-- Link de redefinição: devolve o id do usuário se o token existe, não foi usado e não expirou.
CREATE OR REPLACE FUNCTION public.fluxon_token_reset_valido(p_hash text)
RETURNS integer LANGUAGE sql STABLE SET search_path = '' AS $$
  SELECT user_id FROM public.tokens
   WHERE hash = p_hash AND tipo = 'reset' AND usado = 0 AND expira > now()
   ORDER BY id DESC LIMIT 1;
$$;

-- Redefine a senha consumindo o token de forma atômica (um link só vale uma vez).
CREATE OR REPLACE FUNCTION public.fluxon_redefinir_senha(p_hash text, p_senha_hash text)
RETURNS boolean LANGUAGE plpgsql SET search_path = '' AS $$
DECLARE t public.tokens%ROWTYPE;
BEGIN
  SELECT * INTO t FROM public.tokens
   WHERE hash = p_hash AND tipo = 'reset' AND usado = 0 AND expira > now()
   ORDER BY id DESC LIMIT 1
   FOR UPDATE;
  IF NOT FOUND THEN
    RETURN false;
  END IF;
  UPDATE public.users
     SET senha_hash = p_senha_hash, tentativas = 0, bloqueado_ate = NULL,
         versao_sessao = versao_sessao + 1
   WHERE id = t.user_id;
  UPDATE public.tokens SET usado = 1 WHERE user_id = t.user_id;
  RETURN true;
END $$;

-- Permissões: a API pública (anon/authenticated) não pode chamar nada daqui.
DO $$
DECLARE f record;
BEGIN
  FOR f IN
    SELECT p.oid::regprocedure AS sig
      FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
     WHERE n.nspname = 'public' AND p.proname LIKE 'fluxon\_%'
  LOOP
    EXECUTE format('REVOKE ALL ON FUNCTION %s FROM PUBLIC', f.sig);
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'anon') THEN
      EXECUTE format('REVOKE ALL ON FUNCTION %s FROM anon, authenticated', f.sig);
    END IF;
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'service_role') THEN
      EXECUTE format('GRANT EXECUTE ON FUNCTION %s TO service_role', f.sig);
    END IF;
  END LOOP;
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'service_role') THEN
    GRANT USAGE ON SCHEMA public TO service_role;
    GRANT ALL ON ALL TABLES IN SCHEMA public TO service_role;
    GRANT ALL ON ALL SEQUENCES IN SCHEMA public TO service_role;
  END IF;
END $$;
