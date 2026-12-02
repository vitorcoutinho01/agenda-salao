# 💇‍♀️ Agenda Online para Salão de Beleza

Sistema web de agendamento para salões: a cliente escolhe os serviços, o profissional, o dia e o horário livre, e o pedido chega pronto no WhatsApp do salão. O salão tem um painel com senha para controlar a agenda, os bloqueios, os serviços e os preços.

🔗 **Demonstração completa:**
- **Site do salão:** [salao.anvoraai.com](https://salao.anvoraai.com), a página de apresentação com serviços, fotos e localização. Todos os botões "Agendar" levam para a agenda.
- **Agenda online:** [agendamento.anvoraai.com](https://agendamento.anvoraai.com), onde a cliente escolhe serviço, profissional, dia e horário.

<p>
  <img src="docs/salao-site.png" width="32%" alt="Site do salão">
  <img src="docs/salao-home.png" width="32%" alt="Página de agendamento">
  <img src="docs/salao-horarios.png" width="32%" alt="Escolha de data e horário">
</p>

## O que o sistema faz

**Página da cliente (`index.html`)**
- Lista de serviços por categoria, com duração e preço (inclusive "a partir de")
- Agendamento em 5 passos: serviços → profissional → data e horário → dados → revisão
- Mostra só os profissionais que fazem **todos** os serviços escolhidos
- Horários calculados pela **duração somada** dos serviços, separados em manhã, tarde e noite
- Status "Aberto / Fechado · abre amanhã às 09:00" calculado pelo horário de funcionamento
- Máscara de telefone, validação de campos e envio do pedido formatado para o WhatsApp
- Toda a personalização do salão fica num único bloco `CONFIG`

**Back-end e painel (`api.php`, `lib.php`, `admin/`)**
- API em PHP com 3 ações: `config`, `slots` (horários livres) e `agendar`
- Cálculo de horários livres considerando agendamentos, almoço, bloqueios e **capacidade** (quantos atendimentos ao mesmo tempo)
- O horário é conferido de novo **dentro de uma trava de arquivo** (`flock`) no momento de salvar, então duas clientes nunca ficam com o mesmo horário
- Painel com senha (`password_hash`), proteção CSRF, limite de tentativas de login e sessão com cookie `httponly`
- Agenda do dia com faturamento previsto, confirmar/cancelar, lembrete pronto no WhatsApp
- Folgas e bloqueios de dia inteiro ou de faixa de horário
- Cadastro de serviços e preços, ativar/desativar sem apagar
- Proteção anti-spam (honeypot) no formulário público

## Tecnologias

`PHP 8` · `JavaScript` · `HTML` · `CSS` · armazenamento em arquivo JSON (sem banco de dados) · hospedagem Hostinger

## Decisões de projeto

- **Sem banco de dados:** os dados ficam num arquivo JSON protegido (`dados/db.php` começa com um `exit` do PHP e a pasta tem `.htaccess` bloqueando acesso). Isso permite instalar em qualquer hospedagem compartilhada só copiando os arquivos.
- **Gravação segura:** toda leitura e escrita passa por `db_tx()`, que usa trava exclusiva (`LOCK_EX`) para evitar dois agendamentos no mesmo horário quando várias pessoas agendam ao mesmo tempo.
- **Um arquivo de configuração por cliente:** o mesmo sistema atende salões diferentes trocando só os dados do salão.

> A página pública desta demonstração usa horários ocupados simulados (`demoOcupados: true`) para mostrar como fica a agenda movimentada.

## Como rodar

```bash
php -S localhost:8000
```

Abra `http://localhost:8000` para a página e `http://localhost:8000/admin/` para o painel. No primeiro acesso ao painel você cria a senha.

---

Desenvolvido por **Vitor Casarim Coutinho** com apoio de ferramentas de IA, como parte do meu trabalho de criação de sites para comércios locais.
