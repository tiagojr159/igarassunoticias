<?php
include 'topo.php';

$baseDir = dirname(__DIR__);
$mediaDir = $baseDir . '/midia';
$dataDir = $baseDir . '/data';
$playlistFile = $dataDir . '/player_musicas.json';
$configFile = $dataDir . '/player_config.json';
$audioExtensoes = ['mp3', 'wav', 'ogg', 'm4a', 'aac'];
$mensagem = '';
$erro = '';

if (!is_dir($mediaDir)) {
    mkdir($mediaDir, 0775, true);
}

if (!is_dir($dataDir)) {
    mkdir($dataDir, 0775, true);
}

function carregarJsonArray(string $arquivo): array
{
    if (!is_file($arquivo)) {
        return [];
    }

    $dados = json_decode((string)file_get_contents($arquivo), true);
    return is_array($dados) ? $dados : [];
}

function salvarJson(string $arquivo, array $dados): bool
{
    return file_put_contents(
        $arquivo,
        json_encode($dados, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    ) !== false;
}

function nomeSeguroArquivo(string $nome): string
{
    $nome = preg_replace('/[^\pL\pN\.\-_ ]+/u', '', $nome) ?: 'musica';
    $nome = preg_replace('/\s+/', ' ', trim($nome)) ?: 'musica';
    return $nome;
}

function montarItemMusica(string $arquivoRelativo): array
{
    $nomeArquivo = basename($arquivoRelativo);
    return [
        'id' => sha1($arquivoRelativo),
        'nome' => pathinfo($nomeArquivo, PATHINFO_FILENAME),
        'arquivo' => $arquivoRelativo,
        'url' => $arquivoRelativo,
        'ativo' => true,
        'adicionado_em' => date('c'),
    ];
}

function sincronizarMidia(array $playlist, string $mediaDir, array $audioExtensoes): array
{
    $porArquivo = [];
    foreach ($playlist as $item) {
        if (!empty($item['arquivo'])) {
            $porArquivo[$item['arquivo']] = $item;
        }
    }

    foreach ($audioExtensoes as $extensao) {
        foreach (glob($mediaDir . '/*.' . $extensao) ?: [] as $arquivoAudio) {
            $arquivoRelativo = 'midia/' . basename($arquivoAudio);
            if (!isset($porArquivo[$arquivoRelativo])) {
                $porArquivo[$arquivoRelativo] = montarItemMusica($arquivoRelativo);
            }
        }
    }

    return array_values($porArquivo);
}

$playlist = sincronizarMidia(carregarJsonArray($playlistFile), $mediaDir, $audioExtensoes);
$config = array_merge([
    'falar_noticia_entre_musicas' => true,
    'falar_hora_antes_noticia' => false,
], carregarJsonArray($configFile));
salvarJson($playlistFile, $playlist);
salvarJson($configFile, $config);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? '';

    if ($acao === 'salvar_config') {
        $config['falar_noticia_entre_musicas'] = isset($_POST['falar_noticia_entre_musicas']);
        $config['falar_hora_antes_noticia'] = isset($_POST['falar_hora_antes_noticia']);
        $mensagem = salvarJson($configFile, $config) ? 'Configurações salvas.' : 'Não foi possível salvar as configurações.';
    }

    if ($acao === 'salvar_playlist') {
        $ativos = $_POST['ativo'] ?? [];
        $nomes = $_POST['nome'] ?? [];
        foreach ($playlist as &$item) {
            $id = $item['id'] ?? sha1((string)($item['arquivo'] ?? ''));
            $item['ativo'] = isset($ativos[$id]);
            if (isset($nomes[$id])) {
                $item['nome'] = trim((string)$nomes[$id]) ?: ($item['nome'] ?? 'Musica');
            }
        }
        unset($item);
        $mensagem = salvarJson($playlistFile, $playlist) ? 'Lista de músicas salva.' : 'Não foi possível salvar a lista.';
    }

    if ($acao === 'upload' && isset($_FILES['musica'])) {
        $arquivo = $_FILES['musica'];
        $extensao = strtolower(pathinfo((string)$arquivo['name'], PATHINFO_EXTENSION));

        if (($arquivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $erro = 'Falha no upload do arquivo.';
        } elseif (!in_array($extensao, $audioExtensoes, true)) {
            $erro = 'Formato inválido. Use MP3, WAV, OGG, M4A ou AAC.';
        } else {
            $nomeFinal = nomeSeguroArquivo(pathinfo((string)$arquivo['name'], PATHINFO_FILENAME)) . '.' . $extensao;
            $destino = $mediaDir . '/' . $nomeFinal;
            if (is_file($destino)) {
                $nomeFinal = pathinfo($nomeFinal, PATHINFO_FILENAME) . '-' . time() . '.' . $extensao;
                $destino = $mediaDir . '/' . $nomeFinal;
            }

            if (move_uploaded_file((string)$arquivo['tmp_name'], $destino)) {
                $playlist[] = montarItemMusica('midia/' . $nomeFinal);
                salvarJson($playlistFile, $playlist);
                $mensagem = 'Música enviada e adicionada ao player.';
            } else {
                $erro = 'Não foi possível mover o arquivo enviado.';
            }
        }
    }

    $playlist = sincronizarMidia($playlist, $mediaDir, $audioExtensoes);
    salvarJson($playlistFile, $playlist);
}
?>
<!doctype html>
<html lang="pt-br">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link href="../styles.css" rel="stylesheet">
  <title>Músicas do Player</title>
</head>
<body>
<div class="container pb-5">
  <div class="d-flex align-items-center justify-content-between mb-4">
    <div>
      <h2 class="mb-1">Músicas do Player</h2>
      <p class="text-secondary mb-0">Gerencie a pasta <code>midia/</code>, a lista JSON e as falas automáticas.</p>
    </div>
    <a href="index.php" class="btn btn-outline-light">Voltar</a>
  </div>

  <?php if ($mensagem): ?>
    <div class="alert alert-success"><?= htmlspecialchars($mensagem) ?></div>
  <?php endif; ?>
  <?php if ($erro): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($erro) ?></div>
  <?php endif; ?>

  <div class="row g-4">
    <div class="col-lg-5">
      <div class="card bg-dark text-white border-success">
        <div class="card-body">
          <h4 class="card-title">Enviar música</h4>
          <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="acao" value="upload">
            <input class="form-control mb-3" type="file" name="musica" accept=".mp3,.wav,.ogg,.m4a,.aac,audio/*" required>
            <button class="btn btn-success w-100" type="submit">Adicionar ao player</button>
          </form>
        </div>
      </div>
    </div>

    <div class="col-lg-7">
      <div class="card bg-dark text-white border-success">
        <div class="card-body">
          <h4 class="card-title">Configurações automáticas</h4>
          <form method="post">
            <input type="hidden" name="acao" value="salvar_config">
            <div class="form-check form-switch mb-3">
              <input class="form-check-input" type="checkbox" role="switch" id="falarNoticias" name="falar_noticia_entre_musicas" <?= !empty($config['falar_noticia_entre_musicas']) ? 'checked' : '' ?>>
              <label class="form-check-label" for="falarNoticias">Falar uma notícia a cada música</label>
            </div>
            <div class="form-check form-switch mb-3">
              <input class="form-check-input" type="checkbox" role="switch" id="falarHora" name="falar_hora_antes_noticia" <?= !empty($config['falar_hora_antes_noticia']) ? 'checked' : '' ?>>
              <label class="form-check-label" for="falarHora">Falar a hora certa antes de cada notícia</label>
            </div>
            <button class="btn btn-success" type="submit">Salvar configurações</button>
          </form>
        </div>
      </div>
    </div>
  </div>

  <form method="post" class="mt-4">
    <input type="hidden" name="acao" value="salvar_playlist">
    <div class="card bg-dark text-white border-success">
      <div class="card-body">
        <div class="d-flex align-items-center justify-content-between mb-3">
          <h4 class="card-title mb-0">Lista de músicas</h4>
          <button class="btn btn-success" type="submit">Salvar lista</button>
        </div>

        <div class="table-responsive">
          <table class="table table-dark table-striped align-middle">
            <thead>
              <tr>
                <th>Ativa</th>
                <th>Nome no player</th>
                <th>Arquivo</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($playlist as $item): ?>
                <?php $id = $item['id'] ?? sha1((string)($item['arquivo'] ?? '')); ?>
                <tr>
                  <td style="width:90px">
                    <input class="form-check-input" type="checkbox" name="ativo[<?= htmlspecialchars($id) ?>]" <?= !empty($item['ativo']) ? 'checked' : '' ?>>
                  </td>
                  <td>
                    <input class="form-control" name="nome[<?= htmlspecialchars($id) ?>]" value="<?= htmlspecialchars($item['nome'] ?? '') ?>">
                  </td>
                  <td><code><?= htmlspecialchars($item['arquivo'] ?? '') ?></code></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$playlist): ?>
                <tr><td colspan="3" class="text-center text-secondary">Nenhuma música encontrada.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </form>
</div>
</body>
</html>
