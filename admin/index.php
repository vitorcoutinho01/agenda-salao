<?php
/* Painel do salão: agenda, bloqueios, serviços e configurações. */
declare(strict_types=1);
require dirname(__DIR__) . '/lib.php';

session_name('salao_admin');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['csrf'];

$db = db_tx();
$cfg = $db['config'];
$page = $_GET['p'] ?? 'agenda';
$flash = $_SESSION['flash'] ?? ''; unset($_SESSION['flash']);

function go(string $q, string $msg = ''): never { if ($msg) $_SESSION['flash'] = $msg; header('Location: ?' . $q); exit; }
function check_csrf(): void { if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) { http_response_code(400); exit('Sessão expirada. Volte e tente de novo.'); } }

/* ---------- Primeiro acesso / login ---------- */
if ($cfg['senha_hash'] === '') {
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $s1 = (string)($_POST['s1'] ?? ''); $s2 = (string)($_POST['s2'] ?? '');
        if (strlen($s1) < 6) $err = 'A senha precisa ter pelo menos 6 caracteres.';
        elseif ($s1 !== $s2) $err = 'As senhas não conferem.';
        else {
            db_tx(function (&$d) use ($s1) { if ($d['config']['senha_hash'] === '') $d['config']['senha_hash'] = password_hash($s1, PASSWORD_DEFAULT); });
            session_regenerate_id(true); $_SESSION['ok'] = true; go('p=agenda', 'Senha criada. Bem-vinda ao painel!');
        }
    }
    layout_auth('Criar senha do painel', 'Primeiro acesso: defina a senha que vai proteger o painel.', $err, true);
    exit;
}
if ($page === 'sair') { session_destroy(); header('Location: ./'); exit; }
if (empty($_SESSION['ok'])) {
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $tries = $_SESSION['tries'] ?? 0;
        if ($tries >= 5 && time() - ($_SESSION['last_try'] ?? 0) < 300) $err = 'Muitas tentativas. Espere 5 minutos.';
        elseif (password_verify((string)($_POST['senha'] ?? ''), $cfg['senha_hash'])) {
            session_regenerate_id(true); $_SESSION['ok'] = true; $_SESSION['tries'] = 0; go('p=agenda');
        } else { $_SESSION['tries'] = $tries + 1; $_SESSION['last_try'] = time(); $err = 'Senha incorreta.'; }
    }
    layout_auth('Entrar no painel', h($cfg['nome']), $err, false);
    exit;
}

/* ---------- Ações ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $a = $_POST['a'] ?? '';

    if ($a === 'status') {
        $id = (string)$_POST['id']; $st = (string)$_POST['status'];
        if (in_array($st, ['pendente', 'confirmado', 'cancelado'], true))
            db_tx(function (&$d) use ($id, $st) { foreach ($d['agendamentos'] as &$x) if ($x['id'] === $id) $x['status'] = $st; });
        go('p=agenda&d=' . urlencode((string)($_POST['d'] ?? '')));
    }
    if ($a === 'excluir') {
        $id = (string)$_POST['id'];
        db_tx(function (&$d) use ($id) { $d['agendamentos'] = array_values(array_filter($d['agendamentos'], fn($x) => $x['id'] !== $id)); });
        go('p=agenda&d=' . urlencode((string)($_POST['d'] ?? '')), 'Agendamento excluído.');
    }
    if ($a === 'novo') {
        $sid = (string)$_POST['servico']; $data = (string)$_POST['data']; $hora = (string)$_POST['hora'];
        $s = null; foreach ($db['servicos'] as $x) if ($x['id'] === $sid) $s = $x;
        if (!$s || !valid_date($data) || !preg_match('/^\d{2}:\d{2}$/', $hora) || trim((string)$_POST['nome']) === '')
            go('p=agenda&d=' . urlencode($data), 'Preencha serviço, data, hora e nome.');
        db_tx(function (&$d) use ($s, $data, $hora) {
            $d['agendamentos'][] = ['id' => uid(), 'data' => $data, 'hora' => $hora, 'servico_id' => $s['id'], 'servico' => $s['nome'],
                'dur' => (int)$s['dur'], 'preco' => (float)$s['preco'], 'nome' => trim(mb_substr((string)$_POST['nome'], 0, 80)),
                'tel' => preg_replace('/\D/', '', (string)$_POST['tel']), 'obs' => trim(mb_substr((string)$_POST['obs'], 0, 300)),
                'status' => 'confirmado', 'criado' => date('Y-m-d H:i')];
        });
        go('p=agenda&d=' . urlencode($data), 'Agendamento adicionado.');
    }
    if ($a === 'bloquear') {
        $data = (string)$_POST['data']; $dia = !empty($_POST['dia_todo']);
        $ini = $dia ? '' : (string)$_POST['ini']; $fim = $dia ? '' : (string)$_POST['fim'];
        if (!valid_date($data) || (!$dia && (!preg_match('/^\d{2}:\d{2}$/', $ini) || !preg_match('/^\d{2}:\d{2}$/', $fim) || $ini >= $fim)))
            go('p=bloqueios', 'Confira a data e os horários do bloqueio.');
        db_tx(function (&$d) use ($data, $ini, $fim) { $d['bloqueios'][] = ['id' => uid(), 'data' => $data, 'ini' => $ini, 'fim' => $fim, 'motivo' => trim(mb_substr((string)$_POST['motivo'], 0, 80))]; });
        go('p=bloqueios', 'Bloqueio adicionado.');
    }
    if ($a === 'desbloquear') {
        $id = (string)$_POST['id'];
        db_tx(function (&$d) use ($id) { $d['bloqueios'] = array_values(array_filter($d['bloqueios'], fn($x) => $x['id'] !== $id)); });
        go('p=bloqueios', 'Bloqueio removido.');
    }
    if ($a === 'servicos') {
        $rows = $_POST['s'] ?? [];
        $list = [];
        foreach ($rows as $r) {
            if (!empty($r['del'])) continue;
            $nome = trim((string)($r['nome'] ?? '')); if ($nome === '') continue;
            $list[] = ['id' => preg_match('/^[a-z0-9]{1,16}$/', (string)($r['id'] ?? '')) ? $r['id'] : uid(),
                'cat' => trim((string)($r['cat'] ?? '')) ?: 'Outros', 'nome' => mb_substr($nome, 0, 60),
                'dur' => max(5, min(600, (int)($r['dur'] ?? 30))), 'preco' => max(0, (float)str_replace(',', '.', (string)($r['preco'] ?? '0'))),
                'ativo' => !empty($r['ativo'])];
        }
        db_tx(function (&$d) use ($list) { $d['servicos'] = $list; });
        go('p=servicos', 'Serviços salvos.');
    }
    if ($a === 'config') {
        $hm = fn($k) => preg_match('/^\d{2}:\d{2}$/', (string)($_POST[$k] ?? '')) ? $_POST[$k] : '';
        $new = [
            'nome' => trim(mb_substr((string)$_POST['nome'], 0, 60)) ?: $cfg['nome'],
            'slogan' => trim(mb_substr((string)$_POST['slogan'], 0, 160)),
            'endereco' => trim(mb_substr((string)$_POST['endereco'], 0, 120)),
            'instagram' => trim(mb_substr((string)$_POST['instagram'], 0, 40)),
            'whatsapp' => preg_replace('/\D/', '', (string)$_POST['whatsapp']),
            'abre' => $hm('abre') ?: $cfg['abre'], 'fecha' => $hm('fecha') ?: $cfg['fecha'],
            'almoco_ini' => $hm('almoco_ini'), 'almoco_fim' => $hm('almoco_fim'),
            'intervalo' => in_array((int)$_POST['intervalo'], [15, 20, 30, 45, 60], true) ? (int)$_POST['intervalo'] : 30,
            'capacidade' => max(1, min(10, (int)$_POST['capacidade'])),
            'dias_fechado' => array_values(array_map('intval', array_intersect((array)($_POST['fechado'] ?? []), ['0','1','2','3','4','5','6']))),
            'dias_frente' => max(7, min(90, (int)$_POST['dias_frente'])),
        ];
        if ($new['whatsapp'] !== '' && strlen($new['whatsapp']) <= 11) $new['whatsapp'] = '55' . $new['whatsapp'];
        db_tx(function (&$d) use ($new) { $d['config'] = array_merge($d['config'], $new); });
        go('p=config', 'Configurações salvas.');
    }
    if ($a === 'senha') {
        $atual = (string)$_POST['atual']; $s1 = (string)$_POST['s1'];
        if (!password_verify($atual, $cfg['senha_hash'])) go('p=config', 'Senha atual incorreta.');
        if (strlen($s1) < 6 || $s1 !== (string)$_POST['s2']) go('p=config', 'A nova senha precisa ter 6+ caracteres e ser igual nos dois campos.');
        db_tx(function (&$d) use ($s1) { $d['config']['senha_hash'] = password_hash($s1, PASSWORD_DEFAULT); });
        go('p=config', 'Senha alterada.');
    }
    go('p=' . urlencode($page));
}

/* ---------- Telas ---------- */
$dias = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
function fdate(string $d): string { global $dias; $t = strtotime($d); return $dias[(int)date('w', $t)] . ', ' . date('d/m', $t); }
function csrf_field(): string { global $csrf; return '<input type="hidden" name="csrf" value="' . h($csrf) . '">'; }

head_html('Painel · ' . $cfg['nome']);
?>
<header class="top">
  <div class="in">
    <strong><?= h($cfg['nome']) ?></strong>
    <a class="ghost" href="../" target="_blank">Ver site ↗</a>
  </div>
  <nav class="in">
    <?php foreach (['agenda' => 'Agenda', 'bloqueios' => 'Folgas e bloqueios', 'servicos' => 'Serviços e preços', 'config' => 'Configurações'] as $k => $v): ?>
      <a href="?p=<?= $k ?>" class="<?= $page === $k ? 'on' : '' ?>"><?= $v ?></a>
    <?php endforeach; ?>
    <a href="?p=sair">Sair</a>
  </nav>
</header>
<main class="in">
<?php if ($flash): ?><div class="flash"><?= h($flash) ?></div><?php endif; ?>

<?php if ($page === 'agenda'):
    $d = valid_date($_GET['d'] ?? '') ? $_GET['d'] : date('Y-m-d');
    $doDia = array_filter($db['agendamentos'], fn($x) => $x['data'] === $d);
    usort($doDia, fn($x, $y) => strcmp($x['hora'], $y['hora']));
    $ativos = array_filter($doDia, fn($x) => $x['status'] !== 'cancelado');
    $total = array_sum(array_map(fn($x) => $x['preco'], $ativos));
    $pend = array_filter($db['agendamentos'], fn($x) => $x['status'] === 'pendente' && $x['data'] >= date('Y-m-d'));
    usort($pend, fn($x, $y) => strcmp($x['data'] . $x['hora'], $y['data'] . $y['hora']));
?>
  <section class="card">
    <div class="dayhead">
      <a class="btn sm ghost2" href="?p=agenda&d=<?= date('Y-m-d', strtotime($d . ' -1 day')) ?>">‹</a>
      <form><input type="hidden" name="p" value="agenda"><input type="date" name="d" value="<?= h($d) ?>" onchange="this.form.submit()"></form>
      <a class="btn sm ghost2" href="?p=agenda&d=<?= date('Y-m-d', strtotime($d . ' +1 day')) ?>">›</a>
      <?php if ($d !== date('Y-m-d')): ?><a class="link" href="?p=agenda">Hoje</a><?php endif; ?>
    </div>
    <p class="muted"><?= fdate($d) ?> · <?= count($ativos) ?> atendimento(s) · previsto <?= brl($total) ?></p>

    <?php if (!$doDia): ?><p class="empty">Nenhum agendamento neste dia.</p><?php endif; ?>
    <?php foreach ($doDia as $x): $fim = min2hm(hm2min($x['hora']) + (int)$x['dur']); ?>
      <div class="ag <?= h($x['status']) ?>">
        <div class="hr"><?= h($x['hora']) ?><small><?= $fim ?></small></div>
        <div class="bd">
          <div class="nm"><?= h($x['nome']) ?> <span class="pill <?= h($x['status']) ?>"><?= h($x['status']) ?></span></div>
          <div class="muted"><?= h($x['servico']) ?> · <?= brl($x['preco']) ?></div>
          <?php if ($x['obs'] !== ''): ?><div class="obs">“<?= h($x['obs']) ?>”</div><?php endif; ?>
          <div class="acts">
            <?php if ($x['tel']):
              $msg = "Olá, {$x['nome']}! Aqui é do {$cfg['nome']}. Seu horário de {$x['servico']} está confirmado para " . fdate($x['data']) . " às {$x['hora']}. Até lá!"; ?>
              <a class="btn sm wa" href="https://wa.me/55<?= h(preg_replace('/^55/', '', $x['tel'])) ?>?text=<?= rawurlencode($msg) ?>">WhatsApp</a>
            <?php endif; ?>
            <?php foreach (['confirmado' => 'Confirmar', 'cancelado' => 'Cancelar', 'pendente' => 'Pendente'] as $st => $lb): if ($st === $x['status']) continue; ?>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="status"><input type="hidden" name="id" value="<?= h($x['id']) ?>"><input type="hidden" name="d" value="<?= h($d) ?>"><input type="hidden" name="status" value="<?= $st ?>"><button class="btn sm ghost2"><?= $lb ?></button></form>
            <?php endforeach; ?>
            <form method="post" onsubmit="return confirm('Excluir este agendamento?')"><?= csrf_field() ?><input type="hidden" name="a" value="excluir"><input type="hidden" name="id" value="<?= h($x['id']) ?>"><input type="hidden" name="d" value="<?= h($d) ?>"><button class="btn sm danger">Excluir</button></form>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </section>

  <?php if ($pend): ?>
  <section class="card">
    <h2>Aguardando confirmação (<?= count($pend) ?>)</h2>
    <?php foreach (array_slice($pend, 0, 15) as $x): ?>
      <a class="row" href="?p=agenda&d=<?= h($x['data']) ?>"><span><?= fdate($x['data']) ?> · <?= h($x['hora']) ?></span><span><?= h($x['nome']) ?> — <?= h($x['servico']) ?></span></a>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>

  <section class="card">
    <h2>Adicionar agendamento</h2>
    <p class="muted">Para clientes que marcaram por telefone ou no balcão.</p>
    <form method="post" class="grid">
      <?= csrf_field() ?><input type="hidden" name="a" value="novo">
      <label class="full">Serviço<select name="servico" required>
        <?php foreach ($db['servicos'] as $s): ?><option value="<?= h($s['id']) ?>"><?= h($s['cat'] . ' · ' . $s['nome'] . ' (' . $s['dur'] . ' min)') ?></option><?php endforeach; ?>
      </select></label>
      <label>Data<input type="date" name="data" value="<?= h($d) ?>" required></label>
      <label>Hora<input type="time" name="hora" step="300" required></label>
      <label>Nome<input name="nome" required></label>
      <label>WhatsApp<input name="tel" inputmode="tel"></label>
      <label class="full">Observação<input name="obs"></label>
      <button class="btn full">Adicionar</button>
    </form>
  </section>

<?php elseif ($page === 'bloqueios'):
    $bl = array_filter($db['bloqueios'], fn($b) => $b['data'] >= date('Y-m-d'));
    usort($bl, fn($x, $y) => strcmp($x['data'] . $x['ini'], $y['data'] . $y['ini']));
?>
  <section class="card">
    <h2>Bloquear dia ou horário</h2>
    <p class="muted">Folga, feriado, compromisso… Os horários bloqueados somem do site.</p>
    <form method="post" class="grid">
      <?= csrf_field() ?><input type="hidden" name="a" value="bloquear">
      <label class="full">Data<input type="date" name="data" value="<?= date('Y-m-d') ?>" required></label>
      <label class="full chk"><input type="checkbox" name="dia_todo" value="1" checked onchange="document.getElementById('hrs').style.display=this.checked?'none':'contents'"> Dia inteiro</label>
      <div id="hrs" style="display:none">
        <label>Das<input type="time" name="ini" value="12:00"></label>
        <label>Até<input type="time" name="fim" value="14:00"></label>
      </div>
      <label class="full">Motivo (opcional)<input name="motivo" placeholder="Ex.: feriado, curso, médico"></label>
      <button class="btn full">Bloquear</button>
    </form>
  </section>
  <section class="card">
    <h2>Próximos bloqueios</h2>
    <?php if (!$bl): ?><p class="empty">Nenhum bloqueio marcado.</p><?php endif; ?>
    <?php foreach ($bl as $b): ?>
      <div class="row">
        <span><?= fdate($b['data']) ?> · <?= $b['ini'] === '' ? 'dia inteiro' : h($b['ini'] . '–' . $b['fim']) ?><?= $b['motivo'] ? ' · ' . h($b['motivo']) : '' ?></span>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="desbloquear"><input type="hidden" name="id" value="<?= h($b['id']) ?>"><button class="btn sm ghost2">Remover</button></form>
      </div>
    <?php endforeach; ?>
    <p class="muted" style="margin-top:12px">Dias da semana em que o salão não abre ficam em <a class="link" href="?p=config">Configurações</a>.</p>
  </section>

<?php elseif ($page === 'servicos'): ?>
  <section class="card">
    <h2>Serviços e preços</h2>
    <p class="muted">Edite e clique em salvar. Desmarque “Ativo” para esconder do site sem apagar.</p>
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="a" value="servicos">
      <div id="svcs">
      <?php foreach ($db['servicos'] as $i => $s): ?>
        <div class="svc">
          <input type="hidden" name="s[<?= $i ?>][id]" value="<?= h($s['id']) ?>">
          <label class="c-cat">Categoria<input name="s[<?= $i ?>][cat]" value="<?= h($s['cat']) ?>" list="cats"></label>
          <label class="c-nome">Serviço<input name="s[<?= $i ?>][nome]" value="<?= h($s['nome']) ?>"></label>
          <label class="c-dur">Minutos<input type="number" min="5" step="5" name="s[<?= $i ?>][dur]" value="<?= (int)$s['dur'] ?>"></label>
          <label class="c-preco">Preço (R$)<input inputmode="decimal" name="s[<?= $i ?>][preco]" value="<?= h(str_replace('.', ',', (string)$s['preco'])) ?>"></label>
          <label class="chk"><input type="checkbox" name="s[<?= $i ?>][ativo]" value="1" <?= !empty($s['ativo']) ? 'checked' : '' ?>> Ativo</label>
          <label class="chk del"><input type="checkbox" name="s[<?= $i ?>][del]" value="1"> Apagar</label>
        </div>
      <?php endforeach; ?>
      </div>
      <datalist id="cats"><?php foreach (array_unique(array_column($db['servicos'], 'cat')) as $c): ?><option value="<?= h($c) ?>"><?php endforeach; ?></datalist>
      <button type="button" class="btn ghost2 full" onclick="addSvc()">+ Novo serviço</button>
      <button class="btn full" style="margin-top:10px">Salvar serviços</button>
    </form>
  </section>
  <script>
    let n = <?= count($db['servicos']) + 100 ?>;
    function addSvc(){
      const i = n++, d = document.createElement('div'); d.className = 'svc';
      d.innerHTML = `<label class="c-cat">Categoria<input name="s[${i}][cat]" list="cats"></label>
        <label class="c-nome">Serviço<input name="s[${i}][nome]"></label>
        <label class="c-dur">Minutos<input type="number" min="5" step="5" name="s[${i}][dur]" value="30"></label>
        <label class="c-preco">Preço (R$)<input inputmode="decimal" name="s[${i}][preco]" value="0"></label>
        <label class="chk"><input type="checkbox" name="s[${i}][ativo]" value="1" checked> Ativo</label>`;
      document.getElementById('svcs').appendChild(d); d.querySelector('input').focus();
    }
  </script>

<?php elseif ($page === 'config'): ?>
  <section class="card">
    <h2>Dados do salão</h2>
    <form method="post" class="grid">
      <?= csrf_field() ?><input type="hidden" name="a" value="config">
      <label class="full">Nome<input name="nome" value="<?= h($cfg['nome']) ?>" required></label>
      <label class="full">Frase de apresentação<input name="slogan" value="<?= h($cfg['slogan']) ?>"></label>
      <label class="full">Endereço<input name="endereco" value="<?= h($cfg['endereco']) ?>"></label>
      <label>Instagram<input name="instagram" value="<?= h($cfg['instagram']) ?>" placeholder="@seusalao"></label>
      <label>WhatsApp que recebe os pedidos<input name="whatsapp" value="<?= h($cfg['whatsapp']) ?>" inputmode="tel" placeholder="12 99999-9999"></label>

      <h3 class="full">Funcionamento</h3>
      <label>Abre às<input type="time" name="abre" value="<?= h($cfg['abre']) ?>"></label>
      <label>Fecha às<input type="time" name="fecha" value="<?= h($cfg['fecha']) ?>"></label>
      <label>Almoço das<input type="time" name="almoco_ini" value="<?= h($cfg['almoco_ini']) ?>"></label>
      <label>até<input type="time" name="almoco_fim" value="<?= h($cfg['almoco_fim']) ?>"></label>
      <div class="full"><span class="lbl">Dias em que <b>não</b> abre</span>
        <div class="days">
          <?php foreach ($dias as $i => $nm): ?><label class="chk"><input type="checkbox" name="fechado[]" value="<?= $i ?>" <?= in_array($i, array_map('intval', $cfg['dias_fechado']), true) ? 'checked' : '' ?>> <?= $nm ?></label><?php endforeach; ?>
        </div>
      </div>
      <label>Horários a cada<select name="intervalo"><?php foreach ([15, 20, 30, 45, 60] as $v): ?><option value="<?= $v ?>" <?= (int)$cfg['intervalo'] === $v ? 'selected' : '' ?>><?= $v ?> min</option><?php endforeach; ?></select></label>
      <label>Atendimentos ao mesmo tempo<input type="number" min="1" max="10" name="capacidade" value="<?= (int)$cfg['capacidade'] ?>"></label>
      <label class="full">Mostrar agenda para os próximos (dias)<input type="number" min="7" max="90" name="dias_frente" value="<?= (int)$cfg['dias_frente'] ?>"></label>
      <button class="btn full">Salvar configurações</button>
    </form>
    <p class="muted" style="margin-top:10px">Com o WhatsApp preenchido, ao agendar a cliente também é levada ao WhatsApp do salão com o pedido pronto.</p>
  </section>
  <section class="card">
    <h2>Trocar senha</h2>
    <form method="post" class="grid">
      <?= csrf_field() ?><input type="hidden" name="a" value="senha">
      <label class="full">Senha atual<input type="password" name="atual" required autocomplete="current-password"></label>
      <label>Nova senha<input type="password" name="s1" required minlength="6" autocomplete="new-password"></label>
      <label>Repita<input type="password" name="s2" required minlength="6" autocomplete="new-password"></label>
      <button class="btn full">Trocar senha</button>
    </form>
  </section>
<?php endif; ?>
</main>
</body></html>
<?php

/* ---------- Layout ---------- */
function head_html(string $title): void { ?>
<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex"><title><?= h($title) ?></title>
<style>
:root{--bg:#f7f2ef;--card:#fff;--ink:#2a1a1f;--muted:#7d6a70;--line:#eadfda;--rose:#b9566f;--soft:#f6e4e8;--ok:#3d7a5a;--warn:#a8761c;--bad:#b23b3b}
*{box-sizing:border-box;margin:0;padding:0}
body{font:15px/1.5 Inter,system-ui,-apple-system,Segoe UI,sans-serif;background:var(--bg);color:var(--ink)}
.in{max-width:760px;margin:0 auto;padding:0 16px}
.top{background:var(--ink);color:#fff;position:sticky;top:0;z-index:5}
.top .in:first-child{display:flex;justify-content:space-between;align-items:center;padding-top:14px;padding-bottom:6px}
.top strong{font-size:17px}
.top nav{display:flex;gap:4px;overflow-x:auto;padding-bottom:10px;scrollbar-width:none}
.top nav a{color:#e9d6dc;text-decoration:none;white-space:nowrap;padding:6px 12px;border-radius:999px;font-size:14px}
.top nav a.on{background:#fff;color:var(--ink);font-weight:600}
.ghost{color:#f0c9b0;text-decoration:none;font-size:14px}
main{padding-top:16px;padding-bottom:40px}
.card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:16px;margin-bottom:14px}
h2{font-size:17px;margin-bottom:6px} h3{font-size:15px;margin-top:8px}
.muted{color:var(--muted);font-size:14px}
.empty{color:var(--muted);padding:18px 0;text-align:center}
.flash{background:#e6f2ec;color:var(--ok);border:1px solid #cfe5d8;padding:10px 14px;border-radius:12px;margin-bottom:14px;font-weight:500}
.btn{display:inline-block;border:0;background:var(--rose);color:#fff;font-weight:600;font-size:15px;font-family:inherit;padding:12px 16px;border-radius:12px;cursor:pointer;text-decoration:none;text-align:center}
.btn.sm{padding:7px 12px;font-size:13px;border-radius:9px}
.btn.ghost2{background:#fff;color:var(--ink);border:1px solid var(--line)}
.btn.danger{background:#fff;color:var(--bad);border:1px solid #efd0d0}
.btn.wa{background:#25a35a}
.full{grid-column:1/-1;width:100%}
.link{color:var(--rose);font-weight:500;text-decoration:none}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:10px 12px;margin-top:10px}
label{display:block;font-size:13px;font-weight:500;color:var(--muted)}
.lbl{font-size:13px;font-weight:500;color:var(--muted)}
input,select{display:block;width:100%;margin-top:4px;border:1px solid var(--line);border-radius:10px;padding:10px;font-size:16px;font-family:inherit;color:var(--ink);background:#fff}
label.chk{display:flex;align-items:center;gap:6px;color:var(--ink);font-size:14px}
label.chk input{width:auto;margin:0}
.days{display:flex;flex-wrap:wrap;gap:6px 14px;margin-top:6px}
.dayhead{display:flex;align-items:center;gap:8px;margin-bottom:6px}
.dayhead form{flex:1} .dayhead input{margin:0}
.ag{display:flex;gap:12px;border-top:1px solid var(--line);padding:12px 0}
.ag .hr{font-weight:700;font-size:16px;min-width:52px}
.ag .hr small{display:block;font-weight:400;color:var(--muted);font-size:12px}
.ag .bd{flex:1;min-width:0}
.ag.cancelado{opacity:.55}
.nm{font-weight:600}
.obs{font-size:13px;color:var(--muted);font-style:italic;margin-top:2px}
.acts{display:flex;flex-wrap:wrap;gap:6px;margin-top:8px}
.pill{font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.4px;padding:2px 8px;border-radius:999px;vertical-align:middle}
.pill.pendente{background:#fbf0d9;color:var(--warn)} .pill.confirmado{background:#e6f2ec;color:var(--ok)} .pill.cancelado{background:#f6e1e1;color:var(--bad)}
.row{display:flex;justify-content:space-between;gap:10px;align-items:center;padding:10px 0;border-top:1px solid var(--line);color:var(--ink);text-decoration:none;font-size:14px;flex-wrap:wrap}
.svc{display:grid;grid-template-columns:1fr 1fr;gap:8px 10px;padding:12px 0;border-top:1px solid var(--line)}
.svc .c-nome{grid-column:1/-1}
.svc .del{color:var(--bad)}
@media(min-width:640px){.svc{grid-template-columns:1.1fr 2fr .7fr .8fr auto auto;align-items:end}.svc .c-nome{grid-column:auto}}
.auth{max-width:380px;margin:12vh auto;padding:0 16px}
.auth .card{padding:24px}
.auth h1{font-size:22px;margin-bottom:4px}
.err{color:var(--bad);font-size:14px;margin-top:10px}
</style></head><body>
<?php }

function layout_auth(string $title, string $sub, string $err, bool $setup): void {
    head_html($title); global $csrf; ?>
<div class="auth"><div class="card">
  <h1><?= h($title) ?></h1><p class="muted"><?= $sub ?></p>
  <form method="post" class="grid" style="grid-template-columns:1fr">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <?php if ($setup): ?>
      <label>Nova senha<input type="password" name="s1" required minlength="6" autocomplete="new-password" autofocus></label>
      <label>Repita a senha<input type="password" name="s2" required minlength="6" autocomplete="new-password"></label>
      <button class="btn">Criar senha e entrar</button>
    <?php else: ?>
      <label>Senha<input type="password" name="senha" required autocomplete="current-password" autofocus></label>
      <button class="btn">Entrar</button>
    <?php endif; ?>
  </form>
  <?php if ($err): ?><p class="err"><?= h($err) ?></p><?php endif; ?>
</div></div></body></html>
<?php }
