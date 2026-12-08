-- SAL — estrutura do banco
-- Importe este arquivo uma única vez, pelo phpMyAdmin do hPanel.
-- Não cria o banco: use o banco que você criou no painel.

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- ---------------------------------------------------------------------
-- Documentos do jogo.
-- Uma tabela só para todas as coleções: é o formato que o jogo já usa,
-- então nenhuma linha do index.html precisa mudar por causa do banco.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS docs (
  col      VARCHAR(40)  NOT NULL,
  id       VARCHAR(64)  NOT NULL,
  data     JSON         NOT NULL,
  seq      BIGINT       NOT NULL,
  deleted  TINYINT(1)   NOT NULL DEFAULT 0,
  PRIMARY KEY (col, id),
  KEY idx_seq (seq),
  KEY idx_col (col, deleted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Contador que só cresce. É ele que faz o jogo baixar só o que mudou,
-- em vez de puxar o banco inteiro a cada poucos segundos.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS contador (
  id  TINYINT NOT NULL PRIMARY KEY,
  n   BIGINT  NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO contador (id, n) VALUES (1, 0)
  ON DUPLICATE KEY UPDATE n = n;

-- ---------------------------------------------------------------------
-- Contas. A senha vai sempre como hash: nunca em texto puro.
-- A PRIMEIRA conta criada vira a dona do jogo (acesso à Curadoria).
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS usuarios (
  id         VARCHAR(64)  NOT NULL PRIMARY KEY,
  email      VARCHAR(160) NOT NULL,
  senha      VARCHAR(255) NOT NULL,
  nome       VARCHAR(40)  NOT NULL,
  is_owner   TINYINT(1)   NOT NULL DEFAULT 0,
  can_edit   TINYINT(1)   NOT NULL DEFAULT 1,
  criado_em  BIGINT       NOT NULL,
  UNIQUE KEY uq_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Travas curtas: impedem duas pessoas de pegarem o mesmo número de série
-- no mesmo instante. Expiram sozinhas.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS travas (
  chave      VARCHAR(100) NOT NULL PRIMARY KEY,
  dono       VARCHAR(64)  NOT NULL,
  expira_em  BIGINT       NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Registro dos arquivos enviados. O arquivo em si fica em /uploads.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS arquivos (
  id           VARCHAR(80)  NOT NULL PRIMARY KEY,
  caminho      VARCHAR(255) NOT NULL,
  tipo         VARCHAR(60)  NOT NULL,
  bytes        BIGINT       NOT NULL,
  enviado_por  VARCHAR(64)  NOT NULL,
  criado_em    BIGINT       NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Links de nova senha. O dono gera, a pessoa escolhe a senha, vence em 1h.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS resets (
  token      VARCHAR(64)  NOT NULL PRIMARY KEY,
  uid        VARCHAR(64)  NOT NULL,
  expira_em  BIGINT       NOT NULL,
  usado      TINYINT(1)   NOT NULL DEFAULT 0,
  KEY idx_uid (uid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Senhas erradas, para travar quem fica tentando. Limpa sozinha.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS tentativas (
  id      BIGINT       NOT NULL AUTO_INCREMENT PRIMARY KEY,
  email   VARCHAR(160) NOT NULL,
  quando  BIGINT       NOT NULL,
  KEY idx_email (email, quando)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Regras iniciais do jogo. Tudo isso é editável depois pela aba Curadoria,
-- sem mexer em código.
-- ---------------------------------------------------------------------
INSERT INTO docs (col, id, data, seq, deleted) VALUES ('config', 'game', '{
  "cooldownHours": 6,
  "extraPackCost": 250,
  "startingCoins": 500,
  "packSize": 3,
  "fuseCount": 3,
  "season": 1,
  "shinySupply": 2,
  "welcomePacks": 5,
  "shinyChance": 10,
  "wishCost": 5,
  "videoMaxSec": 10,
  "videoMaxW": 480,
  "videoFps": 15,
  "roubaChance": 50,
  "roubaJanelaH": 48,
  "roubaHoras": [6, 14, 22],
  "escudosPorConta": 3,
  "custoTentativa": 500,
  "custoCadeado": 1000,
  "custoSalDuplo": 1000,
  "missaoPremio": 150,
  "premioEnvio": 200,
  "missaoPremios": {},
  "festaHora": "",
  "festaCartas": [],
  "odds":    {"comum": 70, "raro": 22, "epico": 6.4, "lendario": 1.3, "resenha": 0.01},
  "supply":  {"comum": 120, "raro": 40, "epico": 12, "lendario": 6, "resenha": 1},
  "payout":  {"comum": 40, "raro": 120, "epico": 350, "lendario": 900, "resenha": 4000},
  "holoMult": 3,
  "holoMin": 1000,
  "assinMult": 3,
  "assinMin": 1000
}', 1, 0) ON DUPLICATE KEY UPDATE col = col;

UPDATE contador SET n = 1 WHERE id = 1 AND n < 1;
