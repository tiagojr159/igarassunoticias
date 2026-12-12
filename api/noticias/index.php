<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function responder(int $status, array $dados): void
{
    http_response_code($status);
    echo json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function campo(stdClass $noticia, string $nome, int $limite): string
{
    $valor = property_exists($noticia, $nome) ? $noticia->$nome : '';
    if (!is_string($valor) || strpos($valor, "\0") !== false) {
        throw new InvalidArgumentException("O campo $nome deve ser um texto válido.");
    }
    $valor = trim($valor);
    if (mb_strlen($valor, 'UTF-8') > $limite) {
        throw new InvalidArgumentException("O campo $nome aceita até $limite caracteres.");
    }
    return $valor;
}

function urlNoticia(string $valor, string $nome): string
{
    $protocolo = strtolower((string) parse_url($valor, PHP_URL_SCHEME));
    if (!filter_var($valor, FILTER_VALIDATE_URL)
        || !in_array($protocolo, ['http', 'https'], true)
        || parse_url($valor, PHP_URL_USER) !== null) {
        throw new InvalidArgumentException("O campo $nome deve ser uma URL HTTP ou HTTPS válida.");
    }
    return explode('#', $valor, 2)[0];
}

function lerNoticia(stdClass $noticia): array
{
    $titulo = campo($noticia, 'titulo', 255);
    $texto = campo($noticia, 'texto', 15000);
    $resumo = campo($noticia, 'resumo', 15000);
    $fonte = campo($noticia, 'fonte', 150);
    $data = campo($noticia, 'data_publicacao', 10);
    $link = urlNoticia(campo($noticia, 'link', 500), 'link');
    $imagem = campo($noticia, 'imagem', 500);

    if ($titulo === '' || ($texto === '' && $resumo === '') || $fonte === '') {
        throw new InvalidArgumentException('Informe titulo, fonte e texto ou resumo.');
    }

    $formato = strpos($data, '/') === false ? 'Y-m-d' : 'd/m/Y';
    $fuso = new DateTimeZone('America/Fortaleza');
    $publicadoEm = DateTimeImmutable::createFromFormat('!' . $formato, $data, $fuso);
    if (!$publicadoEm || $publicadoEm->format($formato) !== $data
        || $publicadoEm->format('Y') < '1000' || $publicadoEm > new DateTimeImmutable('today', $fuso)) {
        throw new InvalidArgumentException('Informe uma data existente, até hoje, em AAAA-MM-DD ou DD/MM/AAAA.');
    }

    $baseSlug = iconv('UTF-8', 'ASCII//TRANSLIT', $titulo);
    $baseSlug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($baseSlug ?: '')), '-');
    $slug = rtrim(substr($baseSlug ?: 'noticia', 0, 230), '-') . '-' . substr(hash('sha256', $link), 0, 16);

    return [
        $titulo,
        $slug,
        $texto !== '' ? $texto : $resumo,
        $fonte,
        $link,
        $imagem === '' ? '' : urlNoticia($imagem, 'imagem'),
        $publicadoEm->format('Y-m-d H:i:s'),
    ];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    responder(405, ['erro' => 'Use POST para publicar notícias.']);
}

$token = getenv('IGARASSU_DOT_TOKEN');
$arquivoToken = dirname(__DIR__, 2) . '/config.dot.local.php';
if (($token === false || $token === '') && is_file($arquivoToken)) {
    $token = require $arquivoToken;
}
if (!is_string($token) || !preg_match('/\A[A-Za-z0-9_-]{43,256}\z/', $token)) {
    responder(503, ['erro' => 'A publicação por API está indisponível.']);
}

$autorizacao = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/\ABearer ([A-Za-z0-9_-]+)\z/i', $autorizacao, $credencial)
    || !hash_equals($token, $credencial[1])) {
    header('WWW-Authenticate: Bearer realm="noticias"');
    responder(401, ['erro' => 'Token ausente ou inválido.']);
}

$tipo = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
if ($tipo !== 'application/json') {
    responder(415, ['erro' => 'Envie Content-Type: application/json.']);
}

$limiteCorpo = 1024 * 1024;
$corpo = file_get_contents('php://input', false, null, 0, $limiteCorpo + 1);
if ($corpo === false) {
    responder(400, ['erro' => 'Não foi possível ler a requisição.']);
}
if (strlen($corpo) > $limiteCorpo) {
    responder(413, ['erro' => 'O JSON deve ter até 1 MiB.']);
}

try {
    $dados = json_decode($corpo, false, 16, JSON_THROW_ON_ERROR);
} catch (JsonException $erro) {
    responder(400, ['erro' => 'JSON inválido.']);
}

$noticias = $dados->noticias ?? null;
if (!is_array($noticias) || count($noticias) > 50) {
    responder(422, ['erro' => 'Informe um array noticias com até 50 itens.']);
}

$lote = [];
foreach ($noticias as $indice => $noticia) {
    try {
        if (!$noticia instanceof stdClass) {
            throw new InvalidArgumentException('A notícia deve ser um objeto.');
        }
        $lote[] = lerNoticia($noticia);
    } catch (InvalidArgumentException $erro) {
        responder(422, ['erro' => $erro->getMessage(), 'item' => $indice + 1]);
    }
}

$resultado = ['inseridas' => 0, 'duplicadas' => 0, 'publicadas' => []];
if (!$lote) {
    responder(200, $resultado);
}

$conn = null;
$transacao = false;
$status = 500;
try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    require dirname(__DIR__, 2) . '/conexao.php';

    // A tabela tem título único. O lock também serializa a verificação de links entre chamadas da API.
    $lock = $conn->query("SELECT GET_LOCK(CONCAT('dot-noticias:', MD5(DATABASE())), 5)")->fetch_row();
    if ((int) $lock[0] !== 1) {
        $status = 503;
        throw new RuntimeException('Não foi possível obter o lock de publicação.');
    }

    $conn->begin_transaction();
    $transacao = true;
    $buscar = $conn->prepare('SELECT id FROM noticias WHERE BINARY noticia_url = BINARY ? LIMIT 1');
    $inserir = $conn->prepare(
        "INSERT INTO noticias (titulo, slug, texto, fonte, noticia_url, imagem_url, publicado_em, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, 'publicado')"
    );
    foreach ($lote as [$titulo, $slug, $texto, $fonte, $link, $imagem, $publicadoEm]) {
        $buscar->bind_param('s', $link);
        $buscar->execute();
        if ($buscar->get_result()->num_rows > 0) {
            $resultado['duplicadas']++;
            continue;
        }

        $inserir->bind_param('sssssss', $titulo, $slug, $texto, $fonte, $link, $imagem, $publicadoEm);
        try {
            $inserir->execute();
        } catch (mysqli_sql_exception $erro) {
            if ($erro->getCode() !== 1062) {
                throw $erro;
            }
            $resultado['duplicadas']++;
            continue;
        }
        $resultado['inseridas']++;
        $resultado['publicadas'][] = ['id' => $inserir->insert_id, 'titulo' => $titulo, 'slug' => $slug];
    }
    $conn->commit();
    $status = $resultado['inseridas'] > 0 ? 201 : 200;
} catch (Throwable $erro) {
    if ($transacao) {
        try {
            $conn->rollback();
        } catch (mysqli_sql_exception $falhaRollback) {
            error_log('[API notícias] Falha ao reverter o lote: ' . $falhaRollback->getCode());
        }
    }
    error_log('[API notícias] Falha ao publicar o lote: ' . get_class($erro) . ' ' . $erro->getCode());
    $resultado = ['erro' => 'Não foi possível publicar o lote. Tente novamente.'];
} finally {
    if ($conn instanceof mysqli) {
        $conn->close();
    }
}

responder($status, $resultado);
