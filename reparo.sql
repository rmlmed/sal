-- SAL — conserto de instalação com import incompleto.
-- Seguro de rodar quantas vezes quiser. Não apaga nada.

SET NAMES utf8mb4;

-- 1. as duas tabelas que faltaram no import
CREATE TABLE IF NOT EXISTS resets (
  token      VARCHAR(64)  NOT NULL PRIMARY KEY,
  uid        VARCHAR(64)  NOT NULL,
  expira_em  BIGINT       NOT NULL,
  usado      TINYINT(1)   NOT NULL DEFAULT 0,
  KEY idx_uid (uid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tentativas (
  id      BIGINT       NOT NULL AUTO_INCREMENT PRIMARY KEY,
  email   VARCHAR(160) NOT NULL,
  quando  BIGINT       NOT NULL,
  KEY idx_email (email, quando)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. deixa as cinco antigas na mesma colação das novas.
--    Sem isso, comparar e-mail entre usuarios e tentativas dá erro 1267
--    e o login quebra com o PHP já tendo começado a responder.
ALTER TABLE docs     CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE contador CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE usuarios CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE travas   CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE arquivos CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- 3. garante a linha do contador, que o jogo usa para sincronizar
INSERT INTO contador (id, n) VALUES (1, 0) ON DUPLICATE KEY UPDATE n = n;

-- 4. confere: tem que listar sete tabelas, todas em utf8mb4_unicode_ci
SELECT table_name AS tabela, table_collation AS colacao
FROM information_schema.tables
WHERE table_schema = DATABASE()
ORDER BY table_name;
