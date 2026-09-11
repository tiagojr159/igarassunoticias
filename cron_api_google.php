<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

$arquivoData = __DIR__ . '/ultima_execucao_google.txt';
$arquivoApi = __DIR__ . '/api_google.php';
$intervaloAtualizacao = 2 * 60 * 60;

function executarACadaDuasHoras(string $arquivoData, string $arquivoApi, int $intervaloAtualizacao): void
{
    if (!file_exists($arquivoData)) {
        file_put_contents($arquivoData, '');
    }

    $ultimaExecucao = trim((string)file_get_contents($arquivoData));
    $ultimoTimestamp = $ultimaExecucao !== '' ? strtotime($ultimaExecucao) : false;

    if ($ultimoTimestamp && (time() - $ultimoTimestamp) < $intervaloAtualizacao) {
        return;
    }

    require $arquivoApi;
    file_put_contents($arquivoData, date('Y-m-d H:i:s'));
}

executarACadaDuasHoras($arquivoData, $arquivoApi, $intervaloAtualizacao);
