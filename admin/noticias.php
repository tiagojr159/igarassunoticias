<?php
// admin/noticias.php
session_start();
error_reporting(0);
if (!isset($_SESSION['admin'])) {
    header('Location: ../login.php');
    exit;
    }

if (empty($_SESSION['csrf_noticias'])) {
    $_SESSION['csrf_noticias'] = bin2hex(random_bytes(32));
}
$csrfNoticias = $_SESSION['csrf_noticias'];
    
    require_once '../conexao.php';
    
/* ======================================================
   FUNÇÃO: COMPRIMIR IMAGEM ATÉ 150KB
====================================================== */
function comprimirImagem($origem, $destino, $maxKB = 150) {
    $info = getimagesize($origem);

    if ($info['mime'] === 'image/png') {
        $img = imagecreatefrompng($origem);
    } else {
        $img = imagecreatefromjpeg($origem);
    }

    $qualidade = 90;
    do {
        imagejpeg($img, $destino, $qualidade);
        $qualidade -= 5;
        clearstatcache();
    } while (filesize($destino) / 1024 > $maxKB && $qualidade > 30);

    imagedestroy($img);
}

/* ======================================================
   UPLOAD DE IMAGEM (AJAX)
====================================================== */
if (isset($_GET['upload_imagem'])) {
    header('Content-Type: application/json');

    if (!isset($_POST['id']) || !isset($_FILES['imagem'])) {
        echo json_encode(['erro' => 'Dados inválidos']);
        exit;
    }

    $id = (int)$_POST['id'];

    // Limite de 30 imagens
    $qtdRes = $conn->query("
        SELECT COUNT(*) AS total
        FROM noticias_imagens
        WHERE noticia_id = $id
    ");
    $total = (int)$qtdRes->fetch_assoc()['total'];

    if ($total >= 30) {
        echo json_encode(['erro' => 'Limite de 30 imagens atingido']);
        exit;
    }

    $dir = '../uploads/noticias/';
    if (!is_dir($dir)) mkdir($dir, 0777, true);

    $nome = 'noticia_' . $id . '_' . time() . '.jpg';
    $destino = $dir . $nome;

    comprimirImagem($_FILES['imagem']['tmp_name'], $destino, 150);

    $kb = round(filesize($destino) / 1024);
    $arquivo = 'uploads/noticias/' . $nome;

    $stmt = $conn->prepare("
        INSERT INTO noticias_imagens (noticia_id, arquivo, tamanho_kb)
        VALUES (?, ?, ?)
    ");
    $stmt->bind_param('isi', $id, $arquivo, $kb);
    $stmt->execute();

    echo json_encode([
        'sucesso' => true,
        'arquivo' => '../' . $arquivo,
        'kb' => $kb,
        'restantes' => 30 - ($total + 1)
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao_noticia'])) {
    $csrf = $_POST['csrf_noticias'] ?? '';
    if (!is_string($csrf) || !hash_equals($csrfNoticias, $csrf)) {
        http_response_code(403);
        exit('Sessão expirada. Atualize a página e tente novamente.');
    }

    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
    $acao = $_POST['acao_noticia'];
    if (!$id || !in_array($acao, ['ocultar', 'restaurar', 'apagar'], true)) {
        http_response_code(400);
        exit('Ação inválida.');
    }

    if ($acao === 'ocultar' || $acao === 'restaurar') {
        $status = $acao === 'ocultar' ? 'arquivado' : 'publicado';
        $stmt = $conn->prepare('UPDATE noticias SET status = ? WHERE id = ? LIMIT 1');
        $stmt->bind_param('si', $status, $id);
        $stmt->execute();
        $mensagem = $acao === 'ocultar' ? 'Notícia ocultada do portal.' : 'Notícia publicada novamente.';
    } else {
        $imagens = [];
        $stmtImagens = $conn->prepare('SELECT arquivo FROM noticias_imagens WHERE noticia_id = ?');
        $stmtImagens->bind_param('i', $id);
        $stmtImagens->execute();
        $resultadoImagens = $stmtImagens->get_result();
        while ($imagem = $resultadoImagens->fetch_assoc()) {
            $imagens[] = $imagem['arquivo'];
        }

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare('DELETE FROM comentarios WHERE noticia_id = ?');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt = $conn->prepare('DELETE FROM noticias_imagens WHERE noticia_id = ?');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt = $conn->prepare('DELETE FROM noticias WHERE id = ? LIMIT 1');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            if ($stmt->affected_rows !== 1) {
                throw new RuntimeException('Notícia não encontrada.');
            }
            $conn->commit();
        } catch (Throwable $erro) {
            $conn->rollback();
            http_response_code(500);
            exit('Não foi possível excluir a notícia.');
        }

        $pastaUploads = realpath(__DIR__ . '/../uploads/noticias');
        if ($pastaUploads !== false) {
            foreach ($imagens as $arquivo) {
                $caminho = realpath(__DIR__ . '/../' . ltrim(str_replace('\\', '/', $arquivo), '/'));
                if ($caminho !== false
                    && strpos($caminho, $pastaUploads . DIRECTORY_SEPARATOR) === 0
                    && is_file($caminho)) {
                    unlink($caminho);
                }
            }
        }
        $mensagem = 'Notícia excluída permanentemente.';
    }

    header('Location: noticias.php?mensagem=' . urlencode($mensagem));
    exit;
}

/* ======================================================
   ATUALIZAR NOTÍCIA
====================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['id'])) {

    $id          = (int)$_POST['id'];
    $titulo      = $_POST['titulo'] ?? '';
    $subtitulo   = $_POST['subtitulo'] ?? null;
    $texto       = $_POST['texto'] ?? '';
    $imagem_url  = $_POST['imagem_url'] ?? null;
    $noticia_url = $_POST['noticia_url'] ?? null;
    $autor       = $_POST['autor'] ?? null;
    $categoria   = $_POST['categoria'] ?? null;
    $tags        = $_POST['tags'] ?? null;
    $fonte       = $_POST['fonte'] ?? null;
    $status      = $_POST['status'] ?? 'rascunho';
    $destaque    = isset($_POST['destaque']) ? 1 : 0;

    $stmt = $conn->prepare("
        UPDATE noticias SET
            titulo=?,
            subtitulo=?,
            texto=?,
            imagem_url=?,
            noticia_url=?,
            autor=?,
            categoria=?,
            tags=?,
            fonte=?,
            status=?,
            destaque=?
        WHERE id=?
        LIMIT 1
    ");

    $stmt->bind_param(
        "ssssssssssii",
        $titulo,
        $subtitulo,
        $texto,
        $imagem_url,
        $noticia_url,
        $autor,
        $categoria,
        $tags,
        $fonte,
        $status,
        $destaque,
        $id
    );

    $stmt->execute();
    $mensagem = "Notícia atualizada com sucesso!";
}

/* ======================================================
   BUSCAR PARA EDIÇÃO
====================================================== */
$editar = null;
if (isset($_GET['editar'])) {
    $id = (int)$_GET['editar'];
    $resEdit = $conn->query("SELECT * FROM noticias WHERE id = $id LIMIT 1");
    $editar = $resEdit->fetch_assoc();

    $resImgs = $conn->query("
        SELECT id, arquivo
        FROM noticias_imagens
        WHERE noticia_id = $id
        ORDER BY id DESC
    ");
}

/* ======================================================
   LISTAR NOTÍCIAS
====================================================== */
$res = $conn->query("
    SELECT id, titulo, status, publicado_em
    FROM noticias
    ORDER BY id DESC
");
require_once 'topo.php';
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
<meta charset="UTF-8">
<title>Admin | Notícias</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
</head>

<body class="bg-dark text-light">
<div class="container mt-4">

<h3>Gerenciar Notícias</h3>

<?php if (!empty($mensagem)): ?>
<div class="alert alert-success"><?= $mensagem ?></div>
<?php endif; ?>

<?php if ($editar): ?>
<div class="card bg-black mb-4">
<div class="card-body">

<h5>Editar Notícia</h5>

<form method="post">
<input type="hidden" name="id" value="<?= $editar['id'] ?>">
<input type="hidden" name="status" value="<?= htmlspecialchars($editar['status'], ENT_QUOTES, 'UTF-8') ?>">

<label>Título</label>
<input class="form-control mb-2" name="titulo" value="<?= htmlspecialchars($editar['titulo']) ?>">

<label>Subtítulo</label>
<input class="form-control mb-2" name="subtitulo" value="<?= htmlspecialchars($editar['subtitulo']) ?>">

<label>Texto</label>
<textarea class="form-control mb-2" name="texto" rows="6"><?= htmlspecialchars($editar['texto']) ?></textarea>

<label>Imagem principal (URL)</label>
<input class="form-control mb-2" name="imagem_url" id="imagem_url"
       value="<?= htmlspecialchars($editar['imagem_url']) ?>">

<!-- ================= UPLOAD GALERIA ================= -->
<label>Galeria da Notícia (até 30 imagens)</label>
<div id="dropArea"
     class="border border-success rounded p-3 text-center mb-3"
     style="cursor:pointer">
    Arraste a imagem aqui (PC) ou clique para escolher (Celular)
    <input type="file" id="fileInput" hidden accept="image/*">
</div>

<div id="preview" class="row">
<?php while ($img = $resImgs->fetch_assoc()): ?>
    <div class="col-4 mb-2">
        <img src="../<?= htmlspecialchars($img['arquivo']) ?>"
             class="img-fluid rounded">
    </div>
<?php endwhile; ?>
</div>

<label>Link da Notícia</label>
<input class="form-control mb-2" name="noticia_url"
       value="<?= htmlspecialchars($editar['noticia_url']) ?>">

<button class="btn btn-success mt-3">Salvar Alterações</button>
</form>

<div class="d-flex flex-wrap gap-2 mt-3">
<form method="post" onsubmit="return confirm('<?= $editar['status'] === 'arquivado' ? 'Publicar novamente' : 'Ocultar' ?> esta notícia?');">
<input type="hidden" name="csrf_noticias" value="<?= htmlspecialchars($csrfNoticias, ENT_QUOTES, 'UTF-8') ?>">
<input type="hidden" name="id" value="<?= (int)$editar['id'] ?>">
<input type="hidden" name="acao_noticia" value="<?= $editar['status'] === 'arquivado' ? 'restaurar' : 'ocultar' ?>">
<button class="btn btn-secondary"><?= $editar['status'] === 'arquivado' ? 'Publicar novamente' : 'Ocultar notícia' ?></button>
</form>
<form method="post" onsubmit="return confirm('Excluir esta notícia permanentemente? Os comentários e as imagens da galeria também serão removidos. Esta ação não pode ser desfeita.');">
<input type="hidden" name="csrf_noticias" value="<?= htmlspecialchars($csrfNoticias, ENT_QUOTES, 'UTF-8') ?>">
<input type="hidden" name="id" value="<?= (int)$editar['id'] ?>">
<input type="hidden" name="acao_noticia" value="apagar">
<button class="btn btn-danger">Excluir permanentemente</button>
</form>
</div>

</div>
</div>
<?php endif; ?>

<?php if (isset($_GET['mensagem'])): ?>
<div class="alert alert-success"><?= htmlspecialchars($_GET['mensagem'], ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>

<table class="table table-dark table-striped">
<tr>
<th>Título</th>
<th>Status</th>
<th>Ações</th>
</tr>
<?php while ($n = $res->fetch_assoc()): ?>
<tr>
<td><?= htmlspecialchars($n['titulo']) ?></td>
<td><?= ucfirst($n['status']) ?></td>
<td>
<a class="btn btn-warning btn-sm" href="?editar=<?= $n['id'] ?>">Editar</a>
</td>
</tr>
<?php endwhile; ?>
</table>

</div>

<script>
const drop = document.getElementById('dropArea');
const fileInput = document.getElementById('fileInput');
const preview = document.getElementById('preview');
const noticiaId = <?= $editar ? (int)$editar['id'] : 0 ?>;

if (drop) {
    drop.onclick = () => fileInput.click();

    drop.ondragover = e => { e.preventDefault(); drop.classList.add('bg-success'); };
    drop.ondragleave = () => drop.classList.remove('bg-success');

    drop.ondrop = e => {
        e.preventDefault();
        drop.classList.remove('bg-success');
        enviar(e.dataTransfer.files[0]);
    };

    fileInput.onchange = e => enviar(e.target.files[0]);
}

function enviar(file) {
    const fd = new FormData();
    fd.append('imagem', file);
    fd.append('id', noticiaId);

    fetch('?upload_imagem=1', {
        method: 'POST',
        body: fd
    })
    .then(r => r.json())
    .then(j => {
        if (j.erro) {
            alert(j.erro);
            return;
        }

        preview.innerHTML += `
            <div class="col-4 mb-2">
                <img src="${j.arquivo}" class="img-fluid rounded">
                <small>${j.kb} KB | Restantes: ${j.restantes}</small>
            </div>
        `;
    });
}
</script>

</body>
</html>
