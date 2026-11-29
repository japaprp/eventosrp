# Continuidade da plataforma Encontro

Atualizado em 10/10/2026. Repositório: https://github.com/japaprp/eventosrp.

## Estado desta entrega

O projeto retomado é a plataforma de locação de espaços, separada do Perifa-Pro. Foram preservadas e verificadas as melhorias locais de busca, fotos, cadastro guiado e comprovante de aceite.

- Catálogo público com Ribeirão Preto, filtros por período, modalidade, capacidade, preço e comodidades; favoritos, comparação e compartilhamento de anúncios.
- Login, cadastro simples e recuperação de senha com Firebase; a configuração externa continua necessária.
- Cadastro de espaços em quatro etapas, horários de entrada/saída, diária/pacote, preparação, até cinco fotos por URL com capa e legendas, prévia e rascunho local por conta.
- Reserva registra regras, localização, cotação e horário do aceite. Cliente e anfitrião acessam o comprovante HTML para imprimir ou salvar como PDF.
- Correções desta rodada: reset da data mínima da busca, status de uploads incompletos, validação do limite monetário do banco e conferência das condições revisadas dentro da transação.
- Reservas concorrentes usam a mesma trava por espaço. Regras e preços alterados exigem nova revisão; parâmetros do navegador não definem o preço final.
- Falha de comunicação após iniciar o checkout mantém o período bloqueado até conferência. Uma aprovação antecipada não é substituída por status pendente.
- Dependências instaladas e registradas em `composer.lock`. Skill local de continuidade: `~/.codex/skills/eventosrp-development/SKILL.md`.

## Validação realizada

| Verificação | Resultado |
| --- | --- |
| Frontend | 18 cenários compartilhados de preço/período e verificações de filtros, cadastro, recuperação de senha simulada, comprovante, revisão e upload |
| PHP de reservas | 18 cenários de período/preço, quatro limites monetários e seis sobreposições |
| PHP de espaços | Campos, horários, mínimo, cotações, preparação, fotos e snapshot de condições aprovados |
| MySQL 8.4.11 | 41 verificações aprovadas em banco local exclusivo e descartável |
| Dependências PHP | Instalação, requisitos da plataforma e auditoria do Composer aprovados; nenhuma vulnerabilidade conhecida reportada na execução |
| HTTP local | Página respondeu 200; consulta de reservas sem autenticação respondeu 401 |

O teste MySQL disputa o mesmo período com dois processos PHP e confirma um único vencedor. Também verifica preparação e entrada no limite permitido, preço vindo do banco, alterações nas condições, capacidade, vínculos, preservação do snapshot e rollback por falha injetada. Checkout e chat são callbacks simulados: falha antes do provedor, timeout, resposta inválida, sucesso e aprovação antecipada.

Não foram feitas compras externas, publicação de regras Firebase, envio real de e-mail ou implantação do site. A inspeção visual pelo Edge foi bloqueada pela revisão automática da ferramenta (`blocked by policy`); a conferência visual responsiva permanece pendente.

## Reproduzir os testes

Com PHP 8.2+, PDO MySQL e mbstring e Node instalados:

```powershell
node tests/frontend.mjs
php tests/booking.php
php tests/spaces.php
```

Para MySQL, use uma instância local de teste. O usuário do banco precisa criar/remover o banco exclusivo da suíte; essas permissões não são uma recomendação para o usuário de produção.

```powershell
$env:ENCONTRO_TEST_DATABASE = 'disposable'
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '3309'
$env:DB_NAME = 'encontro_test_validacao'
$env:DB_USER = 'root'
$env:DB_PASSWORD = ''
php tests/mysql.php
```

O nome informado precisa começar com `encontro_test_`; a suíte cria seu próprio banco com sufixo aleatório e remove apenas o banco que criou. Ausência da confirmação, host remoto ou nome `encontro` são recusados antes da conexão. Ela não lê `.env`. A porta 3309 e a conta local sem senha pertencem à instância descartável usada nesta rodada.

Neste computador, as ferramentas portáteis ficam em `tools/`, ignorada pelo Git. Use `tools/node.exe` e `tools/php82/php.exe -c tools/events-php.ini` nos comandos acima. A instância de teste deve ser iniciada para executar a suíte.

## Próximas etapas

1. Configurar o ambiente de homologação: MySQL com usuário restrito, domínio HTTPS e `.env` fora da pasta pública. Banco novo importa `schema.sql`; banco existente aplica 002, 003 e 004 em ordem, após backup. Nenhuma migração foi executada em dados de operação.
2. Configurar Firebase Authentication, recuperação de senha, domínios autorizados e regras do Realtime Database. Conferir acesso de cliente, anfitrião e conta sem vínculo às conversas e aos dados privados.
3. Configurar Mercado Pago com contas e credenciais de teste e segredo de webhook. Homologar compra, assinatura, confirmação do valor, repetição de notificações e pagamento aprovado após uma falha de comunicação. O retorno do navegador não confirma pagamento.
4. Definir rotina operacional de conciliação, cancelamentos, reembolsos, retenção de reservas pendentes e repasses a anfitriões. Não expirar reservas automaticamente enquanto houver um checkout que possa ser pago. A conta da plataforma recebe os pagamentos; não há split automático.
5. Conferir o layout em desktop, tablet e celular, substituir anúncios/fotos demonstrativos e revisar textos legais com os dados reais da operadora.

Continuam necessários limites de upload/armazenamento e limpeza de fotos órfãs, além de monitoramento, backup e limites de requisições na infraestrutura. O limite de cinco fotos por URL é por anúncio; não limita sozinho o armazenamento acumulado.

Publicar a branch ou a PR no GitHub disponibiliza o código para revisão; não implanta o site nem configura provedores.

## Referências para homologação

- [Contas de teste Mercado Pago](https://www.mercadopago.com.br/developers/pt/docs/checkout-pro-preferences/test-accounts)
- [Preferências Checkout Pro](https://www.mercadopago.com.br/developers/pt/reference/online-payments/checkout-pro-preferences/overview)
- [Configurar Firebase Authentication](https://firebase.google.com/docs/auth/web/start)
- [Regras do Realtime Database](https://firebase.google.com/docs/database/security/rules-conditions)


## Conta, galeria e reserva — 21/10/2026

- A conta exibe dados do perfil, reservas e espaços anunciados; o botão para reservar inicia o login e continua para a reserva após autenticar.
- O catálogo apresenta descrições e abre a galeria do anúncio. Anúncios legados usam a lista de fotos como fallback quando não há detalhes de capa.
- O login por e-mail e Google compartilha o fluxo de autenticação. O Firebase Authentication inicializa separado do Realtime Database, opcional para login/reserva e usado pelo chat.
- A integração foi reconciliada com a versão atual de `main` e as mudanças estão na PR #1. O Render acompanha `main`; migração 004 e verificações de configuração operacional precisam ocorrer antes de anunciar reservas e pagamentos reais.
- A API pública e a disponibilidade ignoram anúncios com `is_demo=1`, e a criação de reserva rejeita demonstrações no servidor. Os exemplos permanecem apenas na prévia; no site conectado, o catálogo inicia vazio até carregar anúncios reais.
- Produção ainda depende de verificar banco e aplicar migração com backup, configurar armazenamento durável para fotos e confirmar credenciais do Mercado Pago em modo de produção. Os anúncios existentes são todos demonstrativos; os anfitriões precisam cadastrar espaços e fotos reais autorizados.
- O teste `node tests/frontend.mjs` passou com 18 cenários, incluindo catálogo sem demos. `git diff --check` passou. Testes PHP/MySQL não foram executados: PHP e Composer não estão instalados neste ambiente.


## Correções de perfil, pagamentos e painel — 29/11/2026

- O perfil passou a aceitar atualização parcial em `POST api.php?action=profile`: o login com Google envia apenas o nome, em vez de tentar gravar um celular vazio e receber 422. O celular continua obrigatório na reserva e é validado por `validPhone()` em `src/users.php`.
- O webhook traduz o status do provedor no estado da reserva (`reservationStatusForPayment()` em `src/payments.php`): recusa/cancelamento viram `failed` e liberam o período, reembolso/estorno viram `cancelled`. Status intermediários não alteram nada e uma aprovação recebida antes do checkout é preservada.
- O painel do proprietário mostra se cada anúncio está publicado ou pausado e exibe contato, número de convidados e mensagem das reservas recebidas, sem depender do chat.
- Textos de FAQ, termos e README foram alinhados ao fluxo real de checkout (o pagamento ocorre no Mercado Pago e a locação só é confirmada após a aprovação); a cópia anterior dizia que os pagamentos estavam desativados.
- Listagem e detalhe toleram anúncios sem `events`/`amenities`, e sair da conta trata falha do Firebase com aviso em vez de deixar a promessa rejeitada.
- Novo teste `tests/users.php` (18 verificações) e novas verificações de status em `tests/payments.php`; ambos entram no workflow `checks.yml`.

## Cancelamento e recusa — 29/11/2026

- `POST api.php?action=cancel-reservation` cancela reservas `pending` (checkout persistido) pelo cliente titular ou pelo anfitrião do espaço. Reservas `creating` recebem 409 e continuam bloqueando o período até a criação do checkout terminar; reservas `approved` exigem atendimento para reembolso.
- Antes de liberar o período, a preferência existente é encerrada no Mercado Pago (`PUT /checkout/preferences/{id}` com `expires` e janela de expiração). Se o provedor falhar, o cancelamento é desfeito e o período continua bloqueado — nunca se libera uma data que ainda poderia receber pagamento.
- Pagamento aprovado depois de um cancelamento é conciliado: volta para `approved` se o período estiver livre; se outra reserva ocupar o intervalo, fica registrado para reembolso manual e no log do servidor.
- Migração `004_reservation_cancellation.sql` adiciona `cancelled_by` e `cancelled_at`; `schema.sql` já inclui as colunas. A migração 004 citada em rodadas anteriores agora existe neste repositório.
- Painel do cliente e do anfitrião ganharam botões de cancelar/recusar, com o motivo do encerramento no status (`Cancelada pelo anfitrião` / `Cancelada por você`).
- Novo teste `tests/reservations.php` cobre permissões, estados, falha do provedor com rollback e conflito de período; `tests/payments.php` valida o encerramento da preferência. A concorrência webhook/reserva passou a ter teste dedicado em MySQL 8.4.
- A suíte `tests/mysql.php` citada em rodadas anteriores não está versionada; a concorrência real segue dependendo de homologação em MySQL.

## Proteção de anúncios demonstrativos em produção — 21/10/2026

A API pública lista somente espaços ativos com `is_demo=0`, e a criação de reserva recusa espaços demonstrativos no servidor. O catálogo informa quando não há anúncios publicados. Esta correção não exige migração e evita que os oito registros atuais, todos demonstrativos, sejam apresentados como ofertas reais. O site precisa de anfitriões cadastrando espaços, fotos e descrições reais autorizadas antes de abrir reservas reais.

## Gate de migração antes do deploy — 29/11/2026

- O trabalho de cancelamento/recusa foi publicado na branch `freebuff/4a18c7c75a9f8a943bd695ec` (commit `a14285e`), passou pelo PR #21 e foi integrado à `main` como `5ce9dec`.
- Depois do merge, a `main` recebeu `712e9a2` (`fix: forward Firebase auth header through Apache`), que corrigiu o repasse do cabeçalho `Authorization` em produção.
- O workflow `Reservas RP checks` (#137) concluiu **success** nesse commit: sintaxe JS, testes de frontend, `booking`, `spaces`, `payments`, `users`, `reservations`, lint PHP e regressão de navegador.
- Novo workflow `MySQL schema e migrações`: sobe MySQL 8.4 descartável, aplica `database/schema.sql`, roda `database/preflight_readonly.sql`, remove `cancelled_by`/`cancelled_at` para reproduzir a base anterior, aplica `database/migrations/004_reservation_cancellation.sql`, confere a ordem das colunas, grava uma reserva cancelada real e exige que o ENUM recuse valor inválido. Isso valida a migração fora deste computador, que não tem MySQL.
- `database/preflight_readonly.sql` é somente leitura e informa quais colunas de 002, 003 e 004 já existem, além da contagem de reservas por status.
- O merge do PR #21 esteve **bloqueado pela migração** até a 004 ser aplicada: `public/api.php` lê `cancelled_by` em `reservations` e `host-reservations`, e `cancelReservation()` grava `cancelled_by`/`cancelled_at`. Sem as colunas, o deploy da `main` retornaria erro SQL nessas rotas.
- Ordem seguida antes do merge:
  1. Backup restaurável do MySQL de produção e teste de restauração.
  2. `mysql -h <host> -u <usuario> -p < database/preflight_readonly.sql` para registrar o estado atual.
  3. `mysql -h <host> -u <usuario> -p < database/migrations/004_reservation_cancellation.sql`.
  4. Repetir o preflight e conferir que `004_reservation_cancellation` mostra 2 de 2 colunas.
  5. Merge do PR #21 e acompanhamento do deploy no Railway; smoke test de `/`, login e das rotas `reservations`, `host-reservations` e `cancel-reservation`.
- Alternativa para banco novo: importar apenas `database/schema.sql`, que já contém as colunas.


## Correções de concorrência e validação final — 29/11/2026

- Commit de hardening na branch do PR #21: `047bae1b6cbdec1e84668472f8f21fe343a25a78` (antes da atualização documental).
- **P2 checkout em criação:** cancelamento de `creating` agora retorna 409; somente `pending` com `preference_id` persistido pode ser cancelado. O teste SQLite confirma que a reserva permanece bloqueando o período e que nenhuma expiração prematura é chamada.
- **P2 webhook concorrente:** a conciliação passou a ocorrer em transação, bloqueando primeiro `spaces.id` e depois a reserva. Esse é o mesmo lock principal de `reserve()`; assim, ou o webhook aprova antes e a nova reserva encontra o período ocupado, ou a criação termina primeiro e o webhook só concilia depois de adquirir o mesmo lock. Para pagamentos após cancelamento, o período é verificado sob o lock; se ocupado, preserva-se o cancelamento e registra-se o pagamento para reembolso manual.
- Novo teste `tests/reservation-concurrency-mysql.php` usa duas conexões MySQL reais, força contenção no lock do espaço, confirma que o webhook aguarda a transação concorrente e verifica tanto o caso de reembolso manual quanto uma aprovação sem conflito.
- CI do commit `047bae1`: **PASS** em `Reservas RP checks` (#140), incluindo frontend, npm, testes PHP, lint e Playwright; **PASS** em `MySQL schema e migrações` (#3), incluindo schema, migração 004 e teste concorrente MySQL.
- A migração 004 já foi aplicada e verificada no MySQL de produção em `railway`; backup lógico da tabela `reservations` foi criado e validado. Isso não equivale a backup integral da base.
- PR #21 permanece aberto e sem merge. Nenhum deploy, compra real ou smoke test em produção foi executado nesta etapa.

## Expiração, saúde e fumaça — 29/11/2026

- Estado integrado: `main` em `712e9a2`. O PR #21 entrou como `5ce9dec` e o deploy publicado já responde `/`, `config.php`, `api.php?action=spaces` e as rotas `reservations`, `host-reservations` e `cancel-reservation`.
- Verificação externa desta rodada, sem credenciais: página inicial 200 com o nome Reservas RP; `config.php` 200 com o Firebase público preenchido; rotas autenticadas devolvem 401 "Sessão inválida" para token falso, o que confirma que o cabeçalho `Authorization` chega ao PHP; webhook sem assinatura devolve 401; `api.php?action=spaces` devolve 200 com lista vazia — todos os anúncios do banco continuam demonstrativos e ocultos, então o catálogo público não tem nada para reservar.
- O primeiro acesso depois de inatividade pode responder 503 na conexão com o MySQL (observado duas vezes nesta rodada). `database()` agora tenta três conexões curtas antes de desistir.
- Novo `api.php?action=health` (somente leitura e sem autenticação) informa banco, credenciais de pagamento, URL pública, Firebase e a contagem de anúncios reais publicados; responde 200 ou 503.
- Novo `bin/expire-pending.php` encerra reservas `pending` cujo checkout não pode mais ser pago: encerra a preferência, consulta os pagamentos da reserva e só grava `failed` com `cancelled_by='system'` quando não há pagamento aproveitável. Sem opções trata apenas períodos já encerrados; `--max-age-days=N` inclui checkouts abandonados; `--dry-run` apenas lista. Reservas presas em `creating` aparecem em `stale_creating` e nunca são liberadas automaticamente. Coberto por `tests/expiry.php` (23 verificações) e incluído no workflow `Reservas RP checks`.
- Novo `tests/smoke-production.php` roda o gate de fumaça em qualquer ambiente publicado, sem credenciais.
- Pendências externas que continuam abertas: configuração do Firebase (domínio autorizado e regras), credenciais de produção do Mercado Pago com webhook registrado, anúncios reais com fotos, textos legais definitivos, backup integral da base com evidência do preflight da 004, agendamento da rotina de expiração e revisão visual em desktop/tablet/celular.
