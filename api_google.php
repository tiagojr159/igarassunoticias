<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

/* ======================================================
   CONEXÃO ROBUSTA 
====================================================== */
$conn = null;

// tenta carregar conexao.php (se existir)
$conexaoPath = __DIR__ . '/conexao.php';
if (file_exists($conexaoPath)) {
    $ret = require $conexaoPath;

    // caso 1: conexao.php define $conn
    if (isset($conn) && $conn instanceof mysqli) {
        // ok
    }
    // caso 2: conexao.php retorna mysqli
    elseif ($ret instanceof mysqli) {
        $conn = $ret;
    }
    // caso 3: conexao.php define $mysqli
    elseif (isset($mysqli) && $mysqli instanceof mysqli) {
        $conn = $mysqli;
    }
}

// fallback: cria conexão aqui
if (!$conn instanceof mysqli) {

    // 🔴 AJUSTE AQUI SE NECESSÁRIO
    $dbHost = 'localhost';
    $dbUser = 'root';
    $dbPass = '';
    $dbName = 'igarassunoticias';

    $conn = @new mysqli($dbHost, $dbUser, $dbPass, $dbName);

    if ($conn->connect_errno) {
        die('Falha ao conectar ao banco: ' . $conn->connect_error);
    }
}

$conn->set_charset('utf8mb4');

/* ======================================================
   FUNÇÃO GERAR SLUG (UTF-8 SAFE)
====================================================== */
function gerarSlug($titulo)
{
    $titulo = mb_convert_encoding($titulo, 'UTF-8', 'UTF-8');
    $titulo = preg_replace('/[^\P{C}]+/u', '', $titulo);

    $slug = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $titulo);
    if ($slug === false) {
        $slug = $titulo;
    }

    $slug = strtolower($slug);
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);

    return trim($slug, '-');
}

function buscarConteudoUrl(string $url): string
{
    if ($url === '') {
        return '';
    }

    $context = stream_context_create([
        'http' => [
            'timeout' => 2,
            'follow_location' => 1,
            'max_redirects' => 5,
            'header' => "User-Agent: Mozilla/5.0 (compatible; IgarassuNoticiasBot/1.0)\r\n",
        ],
        'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
        ],
    ]);

    $html = @file_get_contents($url, false, $context);
    if (!$html || strlen($html) < 500) {
        return '';
    }

    $html = preg_replace('/<script\b[^>]*>.*?<\/script>/is', ' ', $html);
    $html = preg_replace('/<style\b[^>]*>.*?<\/style>/is', ' ', $html);
    $html = preg_replace('/<noscript\b[^>]*>.*?<\/noscript>/is', ' ', $html);

    $paragraphs = [];
    if (preg_match_all('/<p\b[^>]*>(.*?)<\/p>/is', $html, $matches)) {
        foreach ($matches[1] as $paragraph) {
            $text = html_entity_decode(strip_tags($paragraph), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = preg_replace('/\s+/', ' ', trim($text));

            if (strlen($text) < 45) {
                continue;
            }

            if (preg_match('/cookies|publicidade|assine|newsletter|compartilhe|whatsapp|instagram|facebook/i', $text)) {
                continue;
            }

            $paragraphs[] = $text;
        }
    }

    $conteudo = trim(implode("\n\n", array_slice($paragraphs, 0, 18)));
    if (strlen($conteudo) > 5000) {
        $conteudo = substr($conteudo, 0, 5000);
    }

    return $conteudo;
}

/* ======================================================
   RSS GOOGLE NEWS
====================================================== */
$rssUrl = 'https://news.google.com/rss/search?q=Igarassu&hl=pt-BR&gl=BR&ceid=BR:pt-419';
$rssConteudo = @file_get_contents($rssUrl);
$rss = $rssConteudo ? @simplexml_load_string($rssConteudo) : false;

if (!$rss || !isset($rss->channel->item)) {
    echo "RSS indisponível\n";
    return;
}

/* ======================================================
   INSERT (BANCO DECIDE DUPLICIDADE)
====================================================== */
$sql = "
INSERT INTO noticias
(
    titulo,
    slug,
    texto,
    noticia_url,
    fonte,
    status,
    publicado_em
)
VALUES (?, ?, ?, ?, ?, 'publicado', ?)
ON DUPLICATE KEY UPDATE
    texto = IF(CHAR_LENGTH(VALUES(texto)) > CHAR_LENGTH(texto), VALUES(texto), texto),
    noticia_url = IF(noticia_url IS NULL OR noticia_url = '', VALUES(noticia_url), noticia_url),
    fonte = IF(fonte IS NULL OR fonte = '', VALUES(fonte), fonte),
    status = 'publicado',
    publicado_em = IF(publicado_em IS NULL, VALUES(publicado_em), publicado_em)
";

$stmt = $conn->prepare($sql);
if (!$stmt) {
    die("Erro no prepare(): " . $conn->error);
}

$inseridas = 0;
$falharam  = 0;
$processadas = 0;
$limitePorExecucao = 8;

foreach ($rss->channel->item as $item) {
    if ($processadas >= $limitePorExecucao) {
        break;
    }

    $titulo = trim((string)$item->title);
    $descricao = trim(html_entity_decode(strip_tags((string)$item->description), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $link   = trim((string)$item->link);
    $fonte  = (string)($item->source ?? 'Google News');
    $data   = strtotime((string)$item->pubDate);

    if ($titulo === '' || !$data) {
        continue;
    }

    $processadas++;

    $link = strtok($link, '?');
    $slug = gerarSlug($titulo);
    $publicadoEm = date('Y-m-d H:i:s', $data);
    $textoCompleto = buscarConteudoUrl($link);
    $texto = strlen($textoCompleto) > strlen($descricao) ? $textoCompleto : $descricao;

    if (trim($texto) === '') {
        $texto = $titulo;
    }

    $stmt->bind_param(
        'ssssss',
        $titulo,
        $slug,
        $texto,
        $link,
        $fonte,
        $publicadoEm
    );

    try {
        $stmt->execute();

        if ($stmt->affected_rows > 0) {
            $inseridas++;
        }

    } catch (mysqli_sql_exception $e) {

        if ($e->getCode() === 1062) {
            $falharam++; // duplicado ignorado
            continue;
        }

        error_log(
            '[API GOOGLE NEWS] Erro: ' . $e->getMessage()
        );
    }
}


$stmt->close();
$conn->close();

//echo "Execução concluída em " . date('d/m/Y H:i:s');
//echo " | Inseridas: {$inseridas}";
//echo " | Falharam: {$falharam}";
