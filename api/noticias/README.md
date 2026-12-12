# Publicação de notícias pelo ChatGPT com Dot

No XAMPP deste projeto, envie `POST http://127.0.0.1:8090/igarassunoticias/api/noticias/index.php`. Para publicar a partir de um cliente externo, configure a mesma rota no endereço público HTTPS do portal, com o prefixo que a hospedagem usar.

O servidor lê o segredo de `IGARASSU_DOT_TOKEN` ou do arquivo local `config.dot.local.php` na raiz do projeto. O formato aceito é uma sequência de 43 a 256 letras ASCII, dígitos, hífens ou sublinhados. Use 32 bytes aleatórios codificados em hexadecimal. Reserve essa credencial para o cliente que fará a publicação. A API autoriza quem apresenta o token.

## Requisição

```http
POST /igarassunoticias/api/noticias/index.php HTTP/1.1
Content-Type: application/json
Authorization: Bearer <TOKEN_PRIVADO>
```

```json
{
  "noticias": [
    {
      "titulo": "Título confirmado da notícia",
      "resumo": "Resumo original escrito a partir da fonte.",
      "fonte": "Nome do veículo ou órgão público",
      "data_publicacao": "2026-12-12",
      "link": "https://example.org/noticia",
      "imagem": ""
    }
  ]
}
```

Use o link direto da matéria original. Envie a data da fonte em `AAAA-MM-DD` ou `DD/MM/AAAA`. A API usa `texto` quando preenchido e, em seguida, `resumo`. O campo `imagem` é opcional e aceita uma URL HTTP ou HTTPS. O limite é de 50 notícias e 1 MiB por requisição. Um lote vazio é aceito.

A resposta traz `inseridas`, `duplicadas` e `publicadas`, com ID, título e slug de cada publicação nova. O código é `201` quando há novas publicações e `200` quando o lote é vazio ou contém apenas duplicatas. Um item inválido retorna `422` com sua posição, começando em 1. Token ausente ou inválido retorna `401`.

## Chamada diária

Configure a rotina no cliente de automação para usar o fuso `America/Fortaleza`, consultar fontes verificáveis de Igarassu e região e publicar apenas matérias novas e confirmadas. Peça resumos em linguagem própria e forneça, para cada item, o link direto e a data da fonte. Envie um lote vazio quando não houver notícias confirmadas. A rotina precisa poder enviar um POST com o cabeçalho de autorização, usando o token guardado como segredo.

[Prompt para colar no Dot](prompt-dot.md)

Para conferir a autenticação no XAMPP sem publicar uma matéria, execute na raiz do projeto:

```powershell
$tokenDot = & C:/xampp/php/php.exe -r "echo require 'config.dot.local.php';"
Invoke-RestMethod -Method Post -Uri 'http://127.0.0.1:8090/igarassunoticias/api/noticias/index.php' `
  -Headers @{ Authorization = "Bearer $tokenDot" } -ContentType 'application/json' `
  -Body '{"noticias":[]}'
Remove-Variable tokenDot
```
