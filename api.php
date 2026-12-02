<?php
/* API pública da página de agendamento. */
declare(strict_types=1);
require __DIR__ . '/lib.php';

$action = $_GET['action'] ?? '';

if ($action === 'config') {
    json_out(public_config(db_tx()));
}

if ($action === 'slots') {
    $db = db_tx();
    $date = (string)($_GET['data'] ?? '');
    $serv = null;
    foreach ($db['servicos'] as $s) if ($s['id'] === ($_GET['servico'] ?? '') && !empty($s['ativo'])) $serv = $s;
    if (!$serv) json_out(['erro' => 'Serviço inválido'], 400);
    json_out(['slots' => slots_for($db, $date, (int)$serv['dur'])]);
}

if ($action === 'agendar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $nome = trim(mb_substr((string)($in['nome'] ?? ''), 0, 80));
    $tel  = preg_replace('/\D/', '', (string)($in['tel'] ?? ''));
    $obs  = trim(mb_substr((string)($in['obs'] ?? ''), 0, 300));
    $date = (string)($in['data'] ?? '');
    $hora = (string)($in['hora'] ?? '');
    if (!empty($in['site'])) json_out(['erro' => 'Inválido'], 400);           // honeypot anti-spam
    if ($nome === '' || strlen($tel) < 10 || strlen($tel) > 13) json_out(['erro' => 'Preencha nome e WhatsApp com DDD.'], 400);
    if (!preg_match('/^\d{2}:\d{2}$/', $hora)) json_out(['erro' => 'Horário inválido.'], 400);

    $result = null;
    db_tx(function (&$db) use ($in, $nome, $tel, $obs, $date, $hora, &$result) {
        $serv = null;
        foreach ($db['servicos'] as $s) if ($s['id'] === ($in['servico'] ?? '') && !empty($s['ativo'])) $serv = $s;
        if (!$serv) { $result = ['erro' => 'Serviço inválido.']; return; }
        $ok = false;
        foreach (slots_for($db, $date, (int)$serv['dur']) as $sl) if ($sl['hora'] === $hora && $sl['livre']) $ok = true;
        if (!$ok) { $result = ['erro' => 'Esse horário acabou de ser ocupado. Escolha outro.']; return; }
        $a = [
            'id' => uid(), 'data' => $date, 'hora' => $hora,
            'servico_id' => $serv['id'], 'servico' => $serv['nome'], 'dur' => (int)$serv['dur'], 'preco' => (float)$serv['preco'],
            'nome' => $nome, 'tel' => $tel, 'obs' => $obs,
            'status' => 'pendente', 'criado' => date('Y-m-d H:i'),
        ];
        $db['agendamentos'][] = $a;
        $result = ['ok' => true, 'agendamento' => $a];
    });
    json_out($result, isset($result['erro']) ? 409 : 200);
}

json_out(['erro' => 'Ação desconhecida'], 404);
