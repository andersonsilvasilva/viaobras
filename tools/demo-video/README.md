# Vídeo de demonstração da landing

Grava o `viaobras-demo.mp4` (e o pôster) a partir do **app real**, com dados **fictícios** em um banco separado.
Sem narração: as legendas são desenhadas na própria página durante a gravação. Rode tudo **nesta pasta**.

> Nunca grave com o banco de desenvolvimento nem com dados de cliente. Use sempre o banco `viaobras_demo`.

## Pré-requisitos

Node ≥ 22, PHP 8.4 e MySQL (Laragon), Google Chrome instalado (o Playwright usa o Chrome, sem baixar navegador).

```bash
npm install
npx playwright install ffmpeg      # componente de vídeo do Playwright (~0,1 MB)
```

## 1. Banco e organização da demo

```bash
mysql -uroot -e "CREATE DATABASE viaobras_demo CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci"
cd ../../viaobras-api
export DB_DATABASE=viaobras_demo DB_USERNAME=root DB_PASSWORD=
php artisan migrate --force
php artisan viaobras:provision --name="Construtora Horizonte" --slug=horizonte-demo \
  --admin-email=demo@horizonte.example --admin-name="Marcos Andrade" --generate-password --yes
# guarde a senha exibida e use-a em DEMO_PW abaixo
```

## 2. Subir API e front (só local)

API, **a partir da pasta `public`** (o `server.php` exige isso). Com opcache e vários processos fica bem mais rápida:

```bash
cd viaobras-api/public
export DB_DATABASE=viaobras_demo DB_USERNAME=root DB_PASSWORD= PHP_CLI_SERVER_WORKERS=6
php -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.validate_timestamps=0 \
  -S 127.0.0.1:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
```

Front, em **build de produção** (o modo `dev` do Vite compila cada tela na primeira visita e deixa a gravação lenta).
Compile para uma pasta temporária, sem mexer no `dist/` do projeto:

```bash
cd viaobras-web
VITE_USE_MOCKS=false VITE_API_URL=http://localhost:8000/api/v1 npx vite build --outDir /tmp/viaobras-demo-dist --emptyOutDir
npx vite preview --outDir /tmp/viaobras-demo-dist --port 5173 --strictPort
```

No Windows use um caminho como `C:/Users/<você>/AppData/Local/Temp/viaobras-demo-dist`. No Git Bash, `export MSYS_NO_PATHCONV=1`.

## 3. Dados fictícios

Os scripts `01` a `14` chamam a API como o administrador da demo e **devem rodar em ordem** (cada um guarda ids em `ids.json`):

```bash
export DEMO_PW='<senha gerada>'
for f in 0*.mjs 1*.mjs; do node "$f" || break; done
```

Cria empresa, clientes, fornecedores, equipe, 3 obras, insumos, um orçamento aprovado, solicitações de compra (uma já
com cotação, pedido e recebimento no estoque), financeiro (contas, categorias, a pagar e a receber), 3 RDOs e uma folha de pagamento.
Se um script falhar, ele imprime o erro de validação da API (campo e motivo): ajuste o payload e rode de novo.
O login da API tem limite de 5 por minuto; a sessão fica em `state.json` para os scripts reaproveitarem.

Não carregam: contratos e medições, cronograma (planejamento) e conciliação OFX. Para mostrá-los, crie os dados antes de gravar.

## 4. Gravar e converter

```bash
node login.mjs     # login pela tela, uma vez: gera browser-state.json
node rec.mjs       # grava raw.webm e segs.json (trechos de carregamento a cortar)
node convert.mjs   # gera viaobras-demo.mp4, viaobras-demo-poster.jpg e sheet.jpg
```

`sheet.jpg` é uma montagem de um quadro a cada 4 s: confira se não há tela em "Carregando…" nem corte errado.
Resultado esperado: cerca de 2 minutos, 1080p, ~5 MB.

## Como o roteiro funciona (`rec.mjs`)

- Uma lista de cenas no fim do arquivo: cada cena navega (`go('/rota')` ou `click('texto')`), mostra uma legenda
  (`cap('título', 'subtítulo')`) e espera alguns segundos. Para um módulo novo, acrescente uma cena.
- Durante cada carregamento uma cortina neutra cobre a área do conteúdo e o tempo é registrado em `segs.json`;
  o `convert.mjs` corta esses trechos. Se um clique não achar o alvo, o script avisa (`! não achei …`) e segue.
- Os seletores são por texto da tela (ex.: `text=ORC-001/2026`). Se um rótulo mudar no app, ajuste aqui.
- Tamanho gravado: 1440×810, convertido para 1920×1080.

## Publicar

Copie `viaobras-demo.mp4` e `viaobras-demo-poster.jpg` para `viaobras-web/public/landing/` e ajuste o texto da seção
em `viaobras-web/src/landing/content.ts` (constante `DEMO`). Os nomes dos arquivos não mudam; se o navegador mostrar
o vídeo antigo por cache, use um nome novo e atualize `DEMO.video` e `DEMO.poster`.

## Limitações conhecidas

- Os rótulos do eixo no gráfico de Pareto aparecem como "CAT" (as 13 linhas do orçamento da demo são todas "catálogo").
- O orçamento da demo está aprovado com BDI 0%. Para mostrar BDI, ajuste BDI e custos indiretos **antes** de aprovar (`06`/`07`).
- Os pedidos de compra acima do limite ficam "pendentes" (aprovação em 2 níveis) — é proposital.
