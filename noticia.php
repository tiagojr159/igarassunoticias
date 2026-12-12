<?php
require_once 'conexao.php';

$slug = $_GET['slug'] ?? '';

if (empty($slug)) {
    header('Location: index.php');
    exit;
}

/* ==========================
   BUSCA NOTÍCIA
========================== */
$sql = "
    SELECT id, titulo, texto, imagem_url, autor, categoria,
           DATE_FORMAT(publicado_em, '%d/%m/%Y') AS data_formatada
    FROM noticias
    WHERE slug = ?
      AND status = 'publicado'
    LIMIT 1
";
$stmt = $conn->prepare($sql);
$stmt->bind_param('s', $slug);
$stmt->execute();
$res = $stmt->get_result();

if ($res->num_rows === 0) {
    die('<h2>Notícia não encontrada</h2>');
}

$noticia = $res->fetch_assoc();
$noticiaId = (int)$noticia['id'];

/* incrementa acessos */
$conn->query("UPDATE noticias SET acessos = acessos + 1 WHERE id = $noticiaId");

/* ==========================
   IMAGENS RELACIONADAS
========================== */
$imgs = $conn->query("
    SELECT arquivo
    FROM noticias_imagens
    WHERE noticia_id = $noticiaId
    ORDER BY criado_em ASC
");

$imagensRelacionadas = [];
if ($imgs && $imgs->num_rows > 0) {
    while ($i = $imgs->fetch_assoc()) {
        $imagensRelacionadas[] = $i['arquivo'];
    }
}

/* ==========================
   DEFINIÇÃO DA IMAGEM DE DESTAQUE
========================== */
if (count($imagensRelacionadas) > 0) {
    $imagemDestaque = $imagensRelacionadas[0];
} elseif (!empty($noticia['imagem_url'])) {
    $imagemDestaque = $noticia['imagem_url'];
} else {
    $imagemDestaque = 'logo.png';
}

/* ==========================
   COMENTÁRIOS
========================== */
$stmtC = $conn->prepare("
    SELECT whatsapp, comentario, criado_em
    FROM comentarios
    WHERE noticia_id = ?
      AND status = 'aprovado'
    ORDER BY criado_em DESC
");
$stmtC->bind_param('i', $noticiaId);
$stmtC->execute();
$comentarios = $stmtC->get_result();

/* ==========================
   OUTRAS NOTÍCIAS
========================== */
$stmt2 = $conn->prepare("
    SELECT titulo, slug, imagem_url,
           DATE_FORMAT(publicado_em, '%d/%m/%Y') AS data_formatada
    FROM noticias
    WHERE slug != ?
      AND status = 'publicado'
    ORDER BY RAND()
    LIMIT 10
");
$stmt2->bind_param('s', $slug);
$stmt2->execute();
$outras = $stmt2->get_result();

$conn->close();
?>
<!DOCTYPE html>
<html lang="pt-BR">

<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars($noticia['titulo']); ?> | Igarassu Notícias</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0f7a43">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="Igarassu Notícias">
    <link rel="manifest" href="manifest.webmanifest">
    <link rel="apple-touch-icon" href="logo.png">
    <link rel="stylesheet" href="styles.css?v=20260911-1730">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>

<body>

    <header>
        <div class="container header-flex">
            <h1>Igarassu Notícias e Rádio Cueiras</h1>
            <div class="header-actions">
                <span class="on-air">● AO VIVO</span>
                <button id="installAppButton" class="install-app-btn" type="button" hidden>Instalar app</button>
            </div>
        </div>
    </header>

    <div class="container main-content">

        <main>

            <a href="index.php" class="btn btn-success mb-3">← Voltar</a>

            <article class="glass">

                <!-- IMAGEM DE DESTAQUE -->
                <img src="<?= htmlspecialchars($imagemDestaque); ?>"
                    style="border-radius:16px;margin-bottom:16px;width:100%;">

                <?php if ($noticia['categoria']): ?>
                    <div class="categoria"><?= htmlspecialchars($noticia['categoria']); ?></div>
                <?php endif; ?>

                <h1><?= htmlspecialchars($noticia['titulo']); ?></h1>

                <div style="color:var(--branco);font-size:14px;margin-bottom:20px;">
                    Publicado em <?= $noticia['data_formatada']; ?>
                    <?php if ($noticia['autor']): ?>
                        | Por <?= htmlspecialchars($noticia['autor']); ?>
                    <?php endif; ?>
                </div>

                <div style="font-size:17px;line-height:1.8;">
                    <?= nl2br(htmlspecialchars($noticia['texto'])); ?>
                </div>

                <!-- GALERIA (SE TIVER MAIS DE UMA IMAGEM) -->
                <?php if (count($imagensRelacionadas) > 1): ?>
                    <div class="row mt-4">
                        <?php foreach ($imagensRelacionadas as $k => $img): ?>
                            <?php if ($k === 0) continue; // pula a imagem de destaque 
                            ?>
                            <div class="col-md-4 col-6 mb-3">
                                <img src="<?= htmlspecialchars($img); ?>"
                                    style="width:100%;border-radius:12px;object-fit:cover;">
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <div class="noticia-action-buttons mt-4">
                    <!-- BOTÃO COMENTAR -->
                    <button class="btn btn-success" data-bs-toggle="modal" data-bs-target="#modalComentario">
                        💬 Comentar
                    </button>

                    <button id="listenFullNewsButton" class="btn btn-success listen-full-news-btn" type="button">
                        <span class="listen-full-news-icon" aria-hidden="true"></span>
                        <span id="listenFullNewsLabel">Ouvir notícia completa</span>
                    </button>
                </div>

            </article>

            <!-- ================= COMENTÁRIOS ================= -->
            <div class="glass mt-4">
                <h4>Comentários</h4>

                <?php if ($comentarios->num_rows === 0): ?>
                    <p style="color:var(--branco)">Nenhum comentário ainda.</p>
                <?php endif; ?>

                <?php while ($c = $comentarios->fetch_assoc()): ?>
                    <div style="border-bottom:1px solid rgba(255,255,255,.1);margin-bottom:12px;padding-bottom:10px;">
                        <?php
                        $whatsapp = preg_replace('/\D/', '', $c['whatsapp']);
                        $final = substr($whatsapp, -2);
                        $whatsappMascara = '•••• ••' . $final;
                        ?>
                        <strong>📱 <?= $whatsappMascara; ?></strong><br>
                        <span style="font-size:12px;color:var(--branco);">
                            <?= date('d/m/Y H:i', strtotime($c['criado_em'])); ?>
                        </span>
                        <p style="margin-top:6px;">
                            <?= nl2br(htmlspecialchars($c['comentario'])); ?>
                        </p>
                    </div>
                <?php endwhile; ?>
            </div>

        </main>

        <aside>

            <div class="widget">
                <div class="widget-header">
                    <h4>Outras Notícias</h4>
                    <span>Seleção curada</span>
                </div>

                <div class="news-sidebar">
                    <?php while ($n = $outras->fetch_assoc()):
                        $thumb = trim($n['imagem_url']) ?: 'logo.png';
                    ?>
                        <article class="news-card">
                            <div class="news-card-media">
                                <img src="<?= htmlspecialchars($thumb); ?>" alt="<?= htmlspecialchars($n['titulo']); ?>">
                            </div>
                            <div class="news-card-body">
                                <p class="news-card-date"><?= $n['data_formatada']; ?></p>
                                <h5><a href="noticia.php?slug=<?= urlencode($n['slug']); ?>"><?= htmlspecialchars($n['titulo']); ?></a></h5>
                                <span class="news-card-label">Ao vivo</span>
                            </div>
                        </article>
                    <?php endwhile; ?>
                </div>

            </div>

        </aside>
    </div>

    <footer>
        <div class="container">
            <p>&copy; <?= date('Y'); ?> Igarassu Notícias e Rádio Cueiras</p>
        </div>
    </footer>

    <!-- MODAL COMENTÁRIO -->
    <style>
        #modalComentario .modal-dialog {
            max-width: 520px;
            margin: 2rem auto;
        }

        #modalComentario .modal-content {
            border-radius: 18px;
            border: 1px solid rgba(255, 255, 255, 0.12);
            background: linear-gradient(145deg, rgba(13, 27, 42, 0.95), rgba(11, 36, 58, 0.9));
            box-shadow: 0 20px 45px rgba(0, 0, 0, 0.4);
            color: #fff;
        }

        #modalComentario .modal-header {
            border-bottom: none;
            padding: 1.6rem 1.8rem 0.8rem;
        }

        #modalComentario .modal-title {
            font-size: 1.25rem;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }

        #modalComentario .btn-close {
            filter: invert(1);
            opacity: 0.7;
        }

        #modalComentario .modal-body {
            padding: 1.5rem 1.8rem 0;
            display: flex;
            flex-direction: column;
            gap: 1rem;
        }

        #modalComentario label {
            font-size: 0.8rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.1em;
            color: rgba(255, 255, 255, 0.9);
            margin-bottom: 0.45rem;
            display: block;
        }

        #modalComentario .form-control {
            border-radius: 12px;
            border: 1px solid rgba(255, 255, 255, 0.25);
            background: rgba(255, 255, 255, 0.07);
            color: #fff;
            padding: 0.85rem 1rem;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        #modalComentario .form-control:focus {
            border-color: #f2c94c;
            box-shadow: 0 0 0 0.15rem rgba(242, 201, 76, 0.4);
        }

        #modalComentario textarea.form-control {
            min-height: 140px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 1rem;
        }

        #modalComentario .captcha-hint {
            font-size: 0.75rem;
            color: rgba(255, 255, 255, 0.6);
            margin-top: 0.35rem;
        }

        #modalComentario .modal-footer {
            border-top: none;
            padding: 1.2rem 1.8rem 1.6rem;
            background: transparent;
            display: flex;
            justify-content: flex-end;
        }

        #modalComentario .btn-submit {
            border-radius: 14px;
            padding: 0.85rem 1.8rem;
            font-weight: 700;
            letter-spacing: 0.08em;
            background: #1d7c3e;
            border: none;
            box-shadow: 0 10px 18px rgba(29, 124, 62, 0.35);
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }

        #modalComentario .btn-submit:hover {
            transform: translateY(-2px);
            background: #26a150;
            box-shadow: 0 12px 22px rgba(26, 155, 78, 0.45);
        }

        @media (max-width: 576px) {
            #modalComentario .modal-dialog {
                margin: 1rem;
            }

            #modalComentario .modal-footer {
                justify-content: center;
            }
        }

        .noticia-action-buttons {
            display: flex;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }

        .listen-full-news-btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-weight: 800;
        }

        .listen-full-news-icon {
            width: 0;
            height: 0;
            border-top: 6px solid transparent;
            border-bottom: 6px solid transparent;
            border-left: 9px solid currentColor;
        }

        .listen-full-news-btn.is-playing .listen-full-news-icon {
            width: 9px;
            height: 12px;
            border-top: 0;
            border-bottom: 0;
            border-left: 3px solid currentColor;
            border-right: 3px solid currentColor;
        }
    </style>

    <div class="modal fade" id="modalComentario" tabindex="-1">
        <div class="modal-dialog">
            <form method="post" action="salvar_comentario.php" class="modal-content">

                <div class="modal-header">
                    <h5 class="modal-title">Enviar comentário</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>

                <div class="modal-body">
                    <input type="hidden" name="noticia_id" value="<?= $noticiaId; ?>">
                    <input type="hidden" name="slug" value="<?= htmlspecialchars($slug); ?>">

                    <div class="form-grid">
                        <div>
                            <label>WhatsApp</label>
                            <input type="text" name="whatsapp" class="form-control" placeholder="(xx) xxxxx-xxxx" required>
                            <small class="captcha-hint">Usaremos apenas para identificar o comentário.</small>
                        </div>

                        <div>
                            <label>Quanto é 3 + 4?</label>
                            <input type="text" name="captcha" class="form-control" placeholder="Resposta" required>
                            <small class="captcha-hint">Ajuda a evitar envios automatizados.</small>
                        </div>
                    </div>

                    <div>
                        <label>Comentário</label>
                        <textarea name="comentario" class="form-control" required></textarea>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="submit" class="btn btn-success btn-submit">Enviar comentário</button>
                </div>

            </form>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <div id="pwaInstallTip" class="pwa-install-tip" role="status" aria-live="polite">
        <div>
            <strong>Instale o app no celular</strong>
            <span id="pwaInstallText">Toque em instalar para abrir o site como aplicativo.</span>
        </div>
        <button id="pwaInstallTipButton" type="button">Instalar</button>
    </div>

    <script>
        let deferredInstallPrompt = null;
        const isMobileDevice = /Android|iPhone|iPad|iPod|IEMobile|Opera Mini/i.test(navigator.userAgent) || (navigator.maxTouchPoints > 1 && /Macintosh/i.test(navigator.userAgent));
        const isIosDevice = /iPhone|iPad|iPod/i.test(navigator.userAgent) || (navigator.maxTouchPoints > 1 && /Macintosh/i.test(navigator.userAgent));
        const isStandalone = window.matchMedia("(display-mode: standalone)").matches || window.navigator.standalone === true;
        const isSecurePwaContext = window.isSecureContext || ["localhost", "127.0.0.1"].includes(window.location.hostname);

        if ("serviceWorker" in navigator && isSecurePwaContext) {
            window.addEventListener("load", () => {
                navigator.serviceWorker.register("/igarassunoticias/service-worker.js", {
                    scope: "/igarassunoticias/"
                }).catch(() => {});
            });
        }

        const installAppButton = document.getElementById("installAppButton");
        const pwaInstallTip = document.getElementById("pwaInstallTip");
        const pwaInstallText = document.getElementById("pwaInstallText");
        const pwaInstallTipButton = document.getElementById("pwaInstallTipButton");
        const listenFullNewsButton = document.getElementById("listenFullNewsButton");
        const listenFullNewsLabel = document.getElementById("listenFullNewsLabel");
        const fullNewsText = <?= json_encode(
            'Notícia completa. ' . $noticia['titulo'] . '. ' . trim(strip_tags((string)$noticia['texto'])),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ); ?>;
        const fullNewsAudio = new Audio();
        fullNewsAudio.preload = "auto";
        let fullNewsAudioUrl = "";
        let fullNewsStopRequested = false;

        const stopFullNewsAudio = () => {
            fullNewsAudio.pause();
            fullNewsStopRequested = true;
            fullNewsAudio.removeAttribute("src");
            fullNewsAudio.load();
            if (fullNewsAudioUrl) {
                URL.revokeObjectURL(fullNewsAudioUrl);
                fullNewsAudioUrl = "";
            }
            if (listenFullNewsButton && listenFullNewsLabel) {
                listenFullNewsButton.classList.remove("is-playing");
                listenFullNewsButton.disabled = false;
                listenFullNewsLabel.textContent = "Ouvir notícia completa";
            }
        };

        const playFullNewsAudio = async () => {
            if (!listenFullNewsButton || !listenFullNewsLabel) {
                return;
            }

            if (listenFullNewsButton.classList.contains("is-playing")) {
                stopFullNewsAudio();
                return;
            }

            stopFullNewsAudio();
            fullNewsStopRequested = false;
            listenFullNewsButton.classList.add("is-playing");
            listenFullNewsButton.disabled = true;
            listenFullNewsLabel.textContent = "Gerando voz";

            try {
                const chunks = splitFullNewsText(fullNewsText, 2200);
                for (let i = 0; i < chunks.length; i++) {
                    if (fullNewsStopRequested) {
                        return;
                    }

                    listenFullNewsLabel.textContent = chunks.length > 1 ? `Gerando voz ${i + 1}/${chunks.length}` : "Gerando voz";
                    await playFullNewsChunk(chunks[i], i, chunks.length);
                }

                stopFullNewsAudio();
            } catch (error) {
                listenFullNewsLabel.textContent = "Voz indisponível";
                listenFullNewsButton.classList.remove("is-playing");
                listenFullNewsButton.disabled = false;
                window.setTimeout(stopFullNewsAudio, 1800);
            }
        };

        const splitFullNewsText = (text, maxLength) => {
            const parts = [];
            let remaining = text.replace(/\s+/g, " ").trim();
            while (remaining.length > maxLength) {
                let cut = remaining.lastIndexOf(". ", maxLength);
                if (cut < maxLength * 0.45) {
                    cut = remaining.lastIndexOf(" ", maxLength);
                }
                if (cut < 1) {
                    cut = maxLength;
                }
                parts.push(remaining.slice(0, cut + 1).trim());
                remaining = remaining.slice(cut + 1).trim();
            }
            if (remaining) {
                parts.push(remaining);
            }
            return parts;
        };

        const playFullNewsChunk = async (text, index, total) => {
            const response = await fetch("api/tts/", {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                    },
                    body: JSON.stringify({
                        text,
                        voice: "pt-BR-AntonioNeural",
                    }),
                });

            if (!response.ok) {
                throw new Error("Falha ao gerar audio neural");
            }

            if (fullNewsStopRequested) {
                return;
            }

            const blob = await response.blob();
            fullNewsAudioUrl = URL.createObjectURL(blob);
            fullNewsAudio.src = fullNewsAudioUrl;
            listenFullNewsButton.disabled = false;
            listenFullNewsLabel.textContent = total > 1 ? `Parar leitura ${index + 1}/${total}` : "Parar leitura";

            await new Promise((resolve, reject) => {
                fullNewsAudio.onended = resolve;
                fullNewsAudio.onerror = reject;
                const playAttempt = fullNewsAudio.play();
                if (playAttempt && typeof playAttempt.catch === "function") {
                    playAttempt.catch(() => {
                        listenFullNewsLabel.textContent = "Clique de novo";
                        listenFullNewsButton.disabled = false;
                        reject();
                    });
                }
            });

            if (fullNewsAudioUrl) {
                URL.revokeObjectURL(fullNewsAudioUrl);
                fullNewsAudioUrl = "";
            }
        };

        if (listenFullNewsButton) {
            listenFullNewsButton.addEventListener("click", playFullNewsAudio);
        }

        const showInstallControls = () => {
            if (isStandalone) {
                return;
            }

            if (pwaInstallTip) {
                pwaInstallTip.classList.add("is-visible");
            }

            if (pwaInstallText && isIosDevice) {
                pwaInstallText.textContent = "No iPhone, toque em Compartilhar e depois em Adicionar a Tela de Inicio.";
            }

            if (pwaInstallText && !isSecurePwaContext) {
                pwaInstallText.textContent = "Para liberar a instalacao automatica, acesse o site por HTTPS.";
            }
        };

        const hideInstallControls = () => {
            if (installAppButton) {
                installAppButton.hidden = true;
            }
            if (pwaInstallTip) {
                pwaInstallTip.classList.remove("is-visible");
            }
        };

        const runInstallFlow = async () => {
            if (deferredInstallPrompt) {
                deferredInstallPrompt.prompt();
                await deferredInstallPrompt.userChoice;
                deferredInstallPrompt = null;
                hideInstallControls();
                return;
            }

            alert(isIosDevice
                ? "Para instalar no iPhone: toque no botao Compartilhar do Safari e escolha 'Adicionar a Tela de Inicio'."
                : (isSecurePwaContext
                    ? "Abra o menu do navegador e toque em 'Instalar app' ou 'Adicionar a tela inicial'."
                    : "No celular, o Chrome so libera instalacao PWA quando o site abre em HTTPS."));
        };

        window.addEventListener("beforeinstallprompt", (event) => {
            event.preventDefault();
            deferredInstallPrompt = event;
            showInstallControls();
        });

        if (installAppButton) {
            installAppButton.addEventListener("click", (event) => {
                event.stopImmediatePropagation();
                runInstallFlow();
            }, true);
        }

        if (pwaInstallTipButton) {
            pwaInstallTipButton.addEventListener("click", runInstallFlow);
        }

        document.addEventListener("pointerdown", (event) => {
            if (!pwaInstallTip || !pwaInstallTip.classList.contains("is-visible")) {
                return;
            }

            if (pwaInstallTip.contains(event.target)) {
                return;
            }

            hideInstallControls();
        });

        if (installAppButton) {
            installAppButton.addEventListener("click", async () => {
                if (deferredInstallPrompt) {
                    deferredInstallPrompt.prompt();
                    await deferredInstallPrompt.userChoice;
                    deferredInstallPrompt = null;
                    installAppButton.hidden = true;
                    return;
                }

                alert("Se o botão automático não aparecer, abra o menu do navegador e toque em 'Instalar app' ou 'Adicionar à tela inicial'.");
            });
        }

        window.addEventListener("appinstalled", () => {
            deferredInstallPrompt = null;
            if (installAppButton) {
                installAppButton.hidden = true;
            }
            hideInstallControls();
        });

        window.addEventListener("load", () => {
            window.setTimeout(showInstallControls, 1200);
        });
    </script>

</body>

</html>
