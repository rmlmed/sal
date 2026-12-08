<?php
/**
 * SAL — API do jogo.
 *
 * PHP puro, sem nenhuma dependência: roda no plano Single da Hostinger,
 * que não tem SSH (logo, nada de composer) nem Node.
 *
 * Tudo entra por este arquivo; o .htaccess ao lado manda /api/... para cá.
 * Roda em PHP 7.4 ou mais novo. Sem composer, sem extensão fora do padrão:
 * precisa só de PDO MySQL, que toda hospedagem compartilhada tem ligado.
 */
declare(strict_types=1);

$cfgPath = __DIR__ . '/config.php';
if (!is_file($cfgPath)) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Falta o arquivo api/config.php. Copie o config.example.php e preencha.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$CFG = require $cfgPath;

function cabecalhos(): void {
    if (headers_sent()) return;
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}
/* qualquer falha inesperada vira JSON: corpo vazio deixa o jogo sem saber o que houve */
set_exception_handler(function (Throwable $e): void {
    if (!headers_sent()) {
        http_response_code(500);
        cabecalhos();
    }
    error_log('SAL: ' . $e->getMessage());
    echo json_encode(['error' => 'O servidor do jogo falhou nessa ação.'], JSON_UNESCAPED_UNICODE);
});

const COLECOES = ['pool','cards','players','queue','ledger','comments','reacts','notifs','festas','leiloes','config','mintlocks'];
const SO_DONO  = ['pool','config'];          // escrita restrita ao dono do jogo
const MAX_BYTES = 20 * 1024 * 1024;          // 20 MB por arquivo
const TIPOS = [
    'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif',
    'image/webp' => 'webp', 'video/mp4' => 'mp4', 'video/webm' => 'webm',
    'video/quicktime' => 'mov',
];

/* ---------------------------------------------------------------- saída */

function responder(array $corpo, int $status = 200) {
    http_response_code($status);
    cabecalhos();
    echo json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function erro(string $msg, int $status = 400) {
    responder(['error' => $msg], $status);
}
function vazio() {
    http_response_code(204);
    cabecalhos();
    exit;
}

/* ---------------------------------------------------------------- banco */

/* o erro cru do PDO não ajuda ninguém; vira instrução, sem vazar a senha */
function motivoDoBanco(string $cru): string {
    $c = strtolower($cru);
    /* 1044 = o usuário existe mas não tem esse banco; 1045 = senha; 1049 = banco não existe */
    if (strpos($c, '[1049]') !== false || strpos($c, 'unknown database') !== false)
        return 'esse banco não existe. Copie o nome exatamente como aparece no hPanel para db_name '
             . '(ele tem o prefixo da conta) e confira se você já criou o banco.';
    if (strpos($c, '[1044]') !== false || strpos($c, 'to database') !== false)
        return 'o usuário existe, mas não tem acesso a esse banco. No hPanel, em Bancos de dados MySQL, '
             . 'confira se db_name está escrito igual ao do painel e se esse usuário está associado a ele.';
    if (strpos($c, 'access denied') !== false)
        return 'usuário ou senha recusados. No hPanel, em Bancos de dados MySQL, confira db_user e db_pass '
             . 'no api/config.php — o usuário tem o prefixo da conta (algo como u123456789_sal) e a senha é a que você '
             . 'definiu ali, não a do painel. Se não lembrar, troque a senha do usuário no hPanel e repita no config.';
    if (strpos($c, 'unknown database') !== false)
        return 'esse banco não existe. Copie o nome exatamente como aparece no hPanel para db_name '
             . '(ele tem o prefixo da conta) e confira se você já criou o banco.';
    if (strpos($c, 'too many connections') !== false || strpos($c, 'max_user_connections') !== false
        || strpos($c, '[1040]') !== false || strpos($c, '[1226]') !== false)
        return 'a hospedagem recusou mais conexões ao MySQL por um instante. É o limite do plano, não um erro '
             . 'de configuração: espere alguns segundos e repita. Se acontecer direto, abra menos pacotes de uma vez.';
    if (strpos($c, 'could not find driver') !== false)
        return 'o PHP desta hospedagem está sem a extensão PDO MySQL. Ligue pdo_mysql no hPanel, '
             . 'em Avançado, Configuração do PHP, aba Extensões.';
    if (strpos($c, 'connection refused') !== false || strpos($c, "can't connect") !== false
        || strpos($c, 'no such file') !== false || strpos($c, 'name or service not known') !== false)
        return 'não achei o servidor MySQL em db_host. Na Hostinger quase sempre é localhost; '
             . 'se o hPanel mostrar outro endereço, use o de lá.';
    if (strpos($c, 'denied for user') !== false)
        return 'esse usuário não tem acesso a esse banco. No hPanel, associe o usuário ao banco.';
    return 'não consegui conectar. Confira db_host, db_name, db_user e db_pass no api/config.php, '
         . 'copiando cada um exatamente como aparece no hPanel.';
}
function db(): PDO {
    global $CFG;
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    /* hospedagem compartilhada corta conexão quando o plano estoura o limite.
       Isso dura milissegundos, então vale tentar de novo antes de devolver erro. */
    $ultimo = '';
    for ($tentativa = 1; $tentativa <= 4; $tentativa++) {
        try {
            $pdo = new PDO(
                sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $CFG['db_host'], $CFG['db_name']),
                $CFG['db_user'],
                $CFG['db_pass'],
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                    PDO::ATTR_TIMEOUT            => 5,
                ]
            );
            return $pdo;
        } catch (Throwable $e) {
            $ultimo = $e->getMessage();
            $t = strtolower($ultimo);
            $cheio = strpos($t, 'too many connections') !== false
                  || strpos($t, 'max_user_connections') !== false
                  || strpos($t, '[1040]') !== false || strpos($t, '[1226]') !== false
                  || strpos($t, 'connection refused') !== false;
            if (!$cheio) break;                 /* erro de configuração: repetir não resolve */
            usleep(120000 * $tentativa);        /* 0,12s, 0,24s, 0,36s */
        }
    }
    erro('Banco de dados: ' . motivoDoBanco($ultimo), 500);
    return $pdo;
}

/** Contador que só cresce. O cliente usa isso para pedir "só o que mudou". */
function proximaSeq(): int {
    $pdo = db();
    $pdo->exec('UPDATE contador SET n = LAST_INSERT_ID(n + 1) WHERE id = 1');
    return (int) $pdo->lastInsertId();
}

/* ------------------------------------------------------------- sessão */

function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function deb64u(string $s): string {
    return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)) ?: '';
}

function criarToken(string $uid): string {
    global $CFG;
    $dados = b64u(json_encode(['uid' => $uid, 'exp' => time() + 60 * 60 * 24 * 30]));
    return $dados . '.' . b64u(hash_hmac('sha256', $dados, $CFG['segredo'], true));
}

function lerToken(?string $tok): ?string {
    global $CFG;
    if (!$tok || substr_count($tok, '.') !== 1) return null;
    [$dados, $assinatura] = explode('.', $tok, 2);
    $esperada = b64u(hash_hmac('sha256', $dados, $CFG['segredo'], true));
    if (!hash_equals($esperada, $assinatura)) return null;
    $p = json_decode(deb64u($dados), true);
    if (!is_array($p) || ($p['exp'] ?? 0) < time()) return null;
    return isset($p['uid']) ? (string) $p['uid'] : null;
}

function tokenDaRequisicao(): ?string {
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (stripos($h, 'Bearer ') === 0) return trim(substr($h, 7));
    return $_COOKIE['sal_tok'] ?? null;
}

function usuarioAtual(): ?array {
    static $u = null;
    static $procurou = false;
    if ($procurou) return $u;
    $procurou = true;
    $uid = lerToken(tokenDaRequisicao());
    if (!$uid) return null;
    $st = db()->prepare('SELECT id, nome, email, is_owner, can_edit FROM usuarios WHERE id = ?');
    $st->execute([$uid]);
    $linha = $st->fetch();
    if (!$linha) return null;
    $u = [
        'id'       => $linha['id'],
        'nome'     => $linha['nome'],
        'canEdit'  => (bool) $linha['can_edit'],
        'isOwner'  => (bool) $linha['is_owner'],
        'canWrite' => (bool) $linha['can_edit'],
    ];
    return $u;
}

function exigirLogin(): array {
    $u = usuarioAtual();
    if (!$u) erro('Entre na sua conta para continuar.', 401);
    return $u;
}

function podeEscrever(string $col, array $u): bool {
    if (in_array($col, SO_DONO, true)) return $u['isOwner'];
    return $u['canWrite'];
}

/* ------------------------------------------- freio de força bruta */

const JANELA_FALHAS = 900;   // 15 minutos
const MAX_FALHAS    = 10;

function tentativasDemais(string $email): bool {
    $st = db()->prepare('SELECT COUNT(*) AS n FROM tentativas WHERE email = ? AND quando > ?');
    $st->execute([$email, time() - JANELA_FALHAS]);
    return (int) $st->fetch()['n'] >= MAX_FALHAS;
}
function registrarFalha(string $email): void {
    db()->prepare('INSERT INTO tentativas (email, quando) VALUES (?, ?)')->execute([$email, time()]);
    /* limpeza oportunista: a tabela nunca cresce sem limite */
    db()->prepare('DELETE FROM tentativas WHERE quando < ?')->execute([time() - JANELA_FALHAS * 4]);
}
function limparFalhas(string $email): void {
    db()->prepare('DELETE FROM tentativas WHERE email = ?')->execute([$email]);
}
/* usado ao trocar a senha: quem redefine volta a poder entrar na hora */
function limparFalhasDoUid(string $uid): void {
    $st = db()->prepare('SELECT email FROM usuarios WHERE id = ?');
    $st->execute([$uid]);
    $linha = $st->fetch();
    if ($linha) limparFalhas((string) $linha['email']);
}

/* -------------------------------------------------------------- entrada */

function corpoJson(): array {
    $bruto = file_get_contents('php://input') ?: '';
    $d = json_decode($bruto, true);
    return is_array($d) ? $d : [];
}

function idNovo(): string { return bin2hex(random_bytes(9)); }

function colValida(string $col): string {
    if (!in_array($col, COLECOES, true)) erro('Coleção desconhecida: ' . $col, 404);
    return $col;
}

/* ---------------------------------------------------------------- rotas */

$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$rota   = trim((string) ($_GET['rota'] ?? ''), '/');
$partes = $rota === '' ? [] : explode('/', $rota);
$p0     = $partes[0] ?? '';

/* ---- sessão ---- */

if ($p0 === 'signup' && $metodo === 'POST') {
    $d     = corpoJson();
    $email = strtolower(trim((string) ($d['email'] ?? '')));
    $senha = (string) ($d['senha'] ?? '');
    $nome  = trim((string) ($d['nome'] ?? ''));

    /* sem e-mail: o nome de usuário é a identidade, e vai na coluna email do banco */
    if ($nome === '') $nome = $email;
    if (!preg_match('/^[a-z0-9._-]{3,24}$/', $email))
        erro('O nome de usuário aceita letras, números, ponto, hífen e _, de 3 a 24 caracteres.');
    if (strlen($senha) < 6) erro('A senha precisa de pelo menos 6 caracteres.');

    $st = db()->prepare('SELECT 1 FROM usuarios WHERE email = ?');
    $st->execute([$email]);
    if ($st->fetch()) erro('Esse nome de usuário já está em uso.', 409);

    $primeiro = (int) db()->query('SELECT COUNT(*) AS n FROM usuarios')->fetch()['n'] === 0;
    $uid      = idNovo();

    db()->prepare('INSERT INTO usuarios (id, email, senha, nome, is_owner, can_edit, criado_em)
                   VALUES (?, ?, ?, ?, ?, 1, ?)')
        ->execute([$uid, $email, password_hash($senha, PASSWORD_DEFAULT), $nome, $primeiro ? 1 : 0, (int) (microtime(true) * 1000)]);

    $tok = criarToken($uid);
    setcookie('sal_tok', $tok, ['expires' => time() + 60 * 60 * 24 * 30, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
    responder([
        'token' => $tok,
        'user'  => ['id' => $uid, 'nome' => $nome, 'canEdit' => true, 'isOwner' => $primeiro, 'canWrite' => true],
    ]);
}

if ($p0 === 'login' && $metodo === 'POST') {
    $d     = corpoJson();
    $email = strtolower(trim((string) ($d['email'] ?? '')));
    $senha = (string) ($d['senha'] ?? '');

    if (tentativasDemais($email)) {
        erro('Senha errada vezes demais. Espere 15 minutos e tente de novo.', 429);
    }

    $st = db()->prepare('SELECT id, nome, senha, is_owner, can_edit FROM usuarios WHERE email = ?');
    $st->execute([$email]);
    $linha = $st->fetch();
    if (!$linha || !password_verify($senha, $linha['senha'])) {
        registrarFalha($email);
        erro('Usuário ou senha não conferem.', 401);
    }
    limparFalhas($email);

    $tok = criarToken($linha['id']);
    setcookie('sal_tok', $tok, ['expires' => time() + 60 * 60 * 24 * 30, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
    responder([
        'token' => $tok,
        'user'  => [
            'id' => $linha['id'], 'nome' => $linha['nome'],
            'canEdit' => (bool) $linha['can_edit'], 'isOwner' => (bool) $linha['is_owner'],
            'canWrite' => (bool) $linha['can_edit'],
        ],
    ]);
}

if ($p0 === 'logout' && $metodo === 'POST') {
    setcookie('sal_tok', '', ['expires' => time() - 3600, 'path' => '/']);
    vazio();
}

if ($p0 === 'me' && $metodo === 'GET') {
    responder(exigirLogin());
}

/* ---- nova senha: o dono gera um link, a pessoa escolhe a senha ---- */

if ($p0 === 'reset' && ($partes[1] ?? '') === 'criar' && $metodo === 'POST') {
    $u = exigirLogin();
    if (!$u['isOwner']) erro('Só o dono do jogo pode gerar esse link.', 403);
    $d   = corpoJson();
    $uid = trim((string) ($d['uid'] ?? ''));
    if ($uid === '') erro('Diga de quem é a conta.');

    $st = db()->prepare('SELECT nome FROM usuarios WHERE id = ?');
    $st->execute([$uid]);
    $alvo = $st->fetch();
    if (!$alvo) erro('Essa conta não existe.', 404);

    /* um link por vez: gerar outro invalida o anterior */
    db()->prepare('DELETE FROM resets WHERE uid = ?')->execute([$uid]);
    $token = bin2hex(random_bytes(24));
    db()->prepare('INSERT INTO resets (token, uid, expira_em, usado) VALUES (?, ?, ?, 0)')
        ->execute([$token, $uid, time() + 3600]);
    limparFalhasDoUid($uid);

    responder(['token' => $token, 'nome' => $alvo['nome'], 'expiraEm' => 3600]);
}

if ($p0 === 'reset' && ($partes[1] ?? '') === 'usar' && $metodo === 'POST') {
    $d     = corpoJson();
    $token = trim((string) ($d['token'] ?? ''));
    $senha = (string) ($d['senha'] ?? '');
    if (strlen($senha) < 6) erro('A senha precisa de pelo menos 6 caracteres.');

    $st = db()->prepare('SELECT uid FROM resets WHERE token = ? AND usado = 0 AND expira_em > ?');
    $st->execute([$token, time()]);
    $linha = $st->fetch();
    if (!$linha) erro('Esse link já foi usado ou venceu. Peça outro.', 410);

    db()->prepare('UPDATE usuarios SET senha = ? WHERE id = ?')
        ->execute([password_hash($senha, PASSWORD_DEFAULT), $linha['uid']]);
    db()->prepare('UPDATE resets SET usado = 1 WHERE token = ?')->execute([$token]);
    limparFalhasDoUid((string) $linha['uid']);

    responder(['ok' => true]);
}

/* ---- nomes das contas, para quem ainda não preencheu o perfil ---- */

if ($p0 === 'profiles' && $metodo === 'GET') {
    exigirLogin();
    $ids = array_values(array_filter(array_map('trim', explode(',', (string) ($_GET['ids'] ?? '')))));
    if (!$ids) responder(new stdClass());
    $ids    = array_slice($ids, 0, 200);
    $marcas = implode(',', array_fill(0, count($ids), '?'));
    $st     = db()->prepare("SELECT id, nome FROM usuarios WHERE id IN ($marcas)");
    $st->execute($ids);
    $saida = [];
    foreach ($st as $linha) $saida[$linha['id']] = ['name' => $linha['nome']];
    responder($saida ?: new stdClass());
}

/* ---- o que mudou desde a última vez ---- */

if ($p0 === 'sync' && $metodo === 'GET') {
    exigirLogin();
    $desde = (int) ($_GET['since'] ?? 0);

    $st = db()->prepare('SELECT col, id, data, deleted, seq FROM docs WHERE seq > ? ORDER BY seq ASC LIMIT 3000');
    $st->execute([$desde]);

    $saida = [];
    $agora = $desde;
    foreach ($st as $linha) {
        $col   = $linha['col'];
        $agora = max($agora, (int) $linha['seq']);
        if (!isset($saida[$col])) $saida[$col] = [];
        if ((int) $linha['deleted'] === 1) {
            $saida[$col][] = ['id' => $linha['id'], 'deleted' => true];
        } else {
            $saida[$col][] = ['id' => $linha['id'], 'data' => json_decode($linha['data'], true) ?: new stdClass()];
        }
    }
    /* na primeira volta o cliente precisa ver as coleções vazias também */
    if ($desde === 0) {
        foreach (COLECOES as $c) if (!isset($saida[$c])) $saida[$c] = [];
    }
    responder(['now' => $agora, 'docs' => $saida ?: new stdClass()]);
}

/* ---- documentos ---- */

if ($p0 === 'doc' && count($partes) >= 3) {
    $col = colValida($partes[1]);
    $id  = $partes[2];
    $u   = exigirLogin();

    if ($metodo === 'GET') {
        $st = db()->prepare('SELECT data FROM docs WHERE col = ? AND id = ? AND deleted = 0');
        $st->execute([$col, $id]);
        $linha = $st->fetch();
        responder($linha
            ? ['exists' => true, 'data' => json_decode($linha['data'], true) ?: new stdClass()]
            : ['exists' => false]);
    }

    if (!podeEscrever($col, $u)) erro('Só o dono do jogo pode mexer nisso.', 403);

    if ($metodo === 'PUT') {
        $dados = corpoJson();
        db()->prepare('INSERT INTO docs (col, id, data, seq, deleted) VALUES (?, ?, ?, ?, 0)
                       ON DUPLICATE KEY UPDATE data = VALUES(data), seq = VALUES(seq), deleted = 0')
            ->execute([$col, $id, json_encode($dados, JSON_UNESCAPED_UNICODE), proximaSeq()]);
        vazio();
    }

    if ($metodo === 'PATCH') {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare('SELECT data FROM docs WHERE col = ? AND id = ? FOR UPDATE');
            $st->execute([$col, $id]);
            $linha  = $st->fetch();
            $atual  = $linha ? (json_decode($linha['data'], true) ?: []) : [];
            $novo   = array_merge($atual, corpoJson());
            $pdo->prepare('INSERT INTO docs (col, id, data, seq, deleted) VALUES (?, ?, ?, ?, 0)
                           ON DUPLICATE KEY UPDATE data = VALUES(data), seq = VALUES(seq), deleted = 0')
                ->execute([$col, $id, json_encode($novo, JSON_UNESCAPED_UNICODE), proximaSeq()]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            erro('Não deu para atualizar o registro.', 500);
        }
        vazio();
    }

    if ($metodo === 'DELETE') {
        /* marca como apagado em vez de sumir: é assim que o sync avisa os outros */
        db()->prepare('INSERT INTO docs (col, id, data, seq, deleted) VALUES (?, ?, ?, ?, 1)
                       ON DUPLICATE KEY UPDATE deleted = 1, seq = VALUES(seq)')
            ->execute([$col, $id, '{}', proximaSeq()]);
        vazio();
    }

    erro('Método não aceito aqui.', 405);
}

/* ---- coleções ---- */

if ($p0 === 'col' && count($partes) >= 2 && $metodo === 'GET') {
    exigirLogin();
    $col   = colValida($partes[1]);
    $campo = isset($_GET['campo']) ? (string) $_GET['campo'] : '';
    $valor = isset($_GET['valor']) ? (string) $_GET['valor'] : '';

    if ($campo !== '') {
        if (!preg_match('/^[A-Za-z0-9_]{1,40}$/', $campo)) erro('Campo de filtro inválido.');
        $st = db()->prepare('SELECT id, data FROM docs
                             WHERE col = ? AND deleted = 0
                               AND JSON_UNQUOTE(JSON_EXTRACT(data, ?)) = ?
                             LIMIT 2000');
        $st->execute([$col, '$."' . $campo . '"', $valor]);
    } else {
        $st = db()->prepare('SELECT id, data FROM docs WHERE col = ? AND deleted = 0 LIMIT 5000');
        $st->execute([$col]);
    }

    $saida = [];
    foreach ($st as $linha) {
        $saida[] = ['id' => $linha['id'], 'data' => json_decode($linha['data'], true) ?: new stdClass()];
    }
    responder($saida);
}

/* ---- travas: dois jogadores não pegam o mesmo número de série ---- */

if ($p0 === 'lock' && count($partes) >= 3 && $metodo === 'POST') {
    $u     = exigirLogin();
    $chave = $partes[1] . '/' . $partes[2];
    $d     = corpoJson();
    $ttl   = max(1000, min(60000, (int) ($d['ttlMs'] ?? 6000)));
    $dono  = (string) ($d['holder'] ?? $u['id']);
    $agora = (int) (microtime(true) * 1000);

    try {
        db()->prepare('INSERT INTO travas (chave, dono, expira_em) VALUES (?, ?, ?)
                       ON DUPLICATE KEY UPDATE
                         dono      = IF(expira_em < VALUES(expira_em) - ' . $ttl . ', VALUES(dono), dono),
                         expira_em = IF(expira_em < VALUES(expira_em) - ' . $ttl . ', VALUES(expira_em), expira_em)')
            ->execute([$chave, $dono, $agora + $ttl]);
        $st = db()->prepare('SELECT dono, expira_em FROM travas WHERE chave = ?');
        $st->execute([$chave]);
        $linha = $st->fetch();
        responder(['acquired' => $linha && $linha['dono'] === $dono && (int) $linha['expira_em'] > $agora]);
    } catch (Throwable $e) {
        responder(['acquired' => false]);
    }
}

/* soltar a trava antes do prazo: quem terminou não segura a fila */
if ($p0 === 'lock' && count($partes) >= 3 && $metodo === 'DELETE') {
    $u     = exigirLogin();
    $chave = $partes[1] . '/' . $partes[2];
    $d     = corpoJson();
    $dono  = (string) ($d['holder'] ?? $u['id']);
    try {
        db()->prepare('DELETE FROM travas WHERE chave = ? AND dono = ?')->execute([$chave, $dono]);
        responder(['released' => true]);
    } catch (Throwable $e) {
        responder(['released' => false]);
    }
}

/* ---- arquivos ---- */

if ($p0 === 'upload' && $metodo === 'POST') {
    $u = exigirLogin();
    if (!$u['canWrite']) erro('Seu acesso é só de leitura.', 403);
    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        $cod = $_FILES['file']['error'] ?? -1;
        if (in_array($cod, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            erro('O arquivo passou do limite do servidor.', 413);
        }
        erro('O envio não chegou completo. Tente de novo.');
    }
    $tmp   = $_FILES['file']['tmp_name'];
    $bytes = (int) $_FILES['file']['size'];
    if ($bytes <= 0 || $bytes > MAX_BYTES) erro('O arquivo precisa ter menos de 20 MB.', 413);

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $tipo  = (string) $finfo->file($tmp);
    if (!isset(TIPOS[$tipo])) erro('Só entram imagem (JPG, PNG, GIF, WEBP) e vídeo (MP4, WEBM, MOV).');

    $dir = dirname(__DIR__) . '/uploads';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) erro('O servidor não conseguiu criar a pasta de uploads.', 500);

    $nome    = bin2hex(random_bytes(12)) . '.' . TIPOS[$tipo];
    $destino = $dir . '/' . $nome;
    if (!move_uploaded_file($tmp, $destino)) erro('Não deu para guardar o arquivo.', 500);
    @chmod($destino, 0644);

    $id = 'uploads/' . $nome;
    db()->prepare('INSERT INTO arquivos (id, caminho, tipo, bytes, enviado_por, criado_em) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$id, $nome, $tipo, $bytes, $u['id'], (int) (microtime(true) * 1000)]);

    responder(['id' => $id]);
}

if ($p0 === 'asset' && count($partes) >= 2 && $metodo === 'DELETE') {
    exigirLogin();
    $id = implode('/', array_slice($partes, 1));
    $st = db()->prepare('SELECT caminho FROM arquivos WHERE id = ?');
    $st->execute([$id]);
    $linha = $st->fetch();
    if ($linha) {
        $alvo = dirname(__DIR__) . '/uploads/' . basename($linha['caminho']);
        if (is_file($alvo)) @unlink($alvo);
        db()->prepare('DELETE FROM arquivos WHERE id = ?')->execute([$id]);
    }
    vazio();
}

erro('Esse endereço não existe na API.', 404);
