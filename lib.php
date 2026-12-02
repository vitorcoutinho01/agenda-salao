<?php
/* Núcleo do site: armazenamento, configuração e cálculo de horários. */
declare(strict_types=1);
date_default_timezone_set('America/Sao_Paulo');

const DATA_DIR  = __DIR__ . '/dados';
const DATA_FILE = DATA_DIR . '/db.php';
const GUARD     = "<?php http_response_code(404); exit; ?>\n";

function default_db(): array {
    return [
        'config' => [
            'nome'        => 'Studio Bella Modelo',
            'slogan'      => 'Cabelo, unhas e beleza com hora marcada. Escolha o serviço e agende em menos de um minuto.',
            'endereco'    => 'Rua Exemplo, 456 · Centro',
            'instagram'   => '@studiobellamodelo',
            'whatsapp'    => '',
            'abre'        => '09:00',
            'fecha'       => '19:00',
            'almoco_ini'  => '',
            'almoco_fim'  => '',
            'intervalo'   => 30,
            'capacidade'  => 1,
            'dias_fechado'=> [0, 1],
            'dias_frente' => 21,
            'senha_hash'  => '',
        ],
        'servicos' => [
            ['id'=>'c1','cat'=>'Cabelo','nome'=>'Corte feminino','dur'=>60,'preco'=>70,'ativo'=>true],
            ['id'=>'c2','cat'=>'Cabelo','nome'=>'Escova','dur'=>45,'preco'=>50,'ativo'=>true],
            ['id'=>'c3','cat'=>'Cabelo','nome'=>'Hidratação','dur'=>60,'preco'=>80,'ativo'=>true],
            ['id'=>'c4','cat'=>'Cabelo','nome'=>'Coloração','dur'=>120,'preco'=>160,'ativo'=>true],
            ['id'=>'c5','cat'=>'Cabelo','nome'=>'Mechas / luzes','dur'=>180,'preco'=>280,'ativo'=>true],
            ['id'=>'c6','cat'=>'Cabelo','nome'=>'Progressiva','dur'=>150,'preco'=>220,'ativo'=>true],
            ['id'=>'u1','cat'=>'Unhas','nome'=>'Mão','dur'=>45,'preco'=>30,'ativo'=>true],
            ['id'=>'u2','cat'=>'Unhas','nome'=>'Pé','dur'=>45,'preco'=>35,'ativo'=>true],
            ['id'=>'u3','cat'=>'Unhas','nome'=>'Pé e mão','dur'=>90,'preco'=>60,'ativo'=>true],
            ['id'=>'u4','cat'=>'Unhas','nome'=>'Esmaltação em gel','dur'=>60,'preco'=>70,'ativo'=>true],
            ['id'=>'u5','cat'=>'Unhas','nome'=>'Alongamento em gel','dur'=>120,'preco'=>150,'ativo'=>true],
            ['id'=>'u6','cat'=>'Unhas','nome'=>'Manutenção do alongamento','dur'=>90,'preco'=>100,'ativo'=>true],
            ['id'=>'s1','cat'=>'Sobrancelha','nome'=>'Design de sobrancelha','dur'=>30,'preco'=>35,'ativo'=>true],
            ['id'=>'s2','cat'=>'Sobrancelha','nome'=>'Design com henna','dur'=>45,'preco'=>50,'ativo'=>true],
            ['id'=>'s3','cat'=>'Sobrancelha','nome'=>'Brow lamination','dur'=>60,'preco'=>110,'ativo'=>true],
            ['id'=>'d1','cat'=>'Depilação','nome'=>'Buço','dur'=>15,'preco'=>15,'ativo'=>true],
            ['id'=>'d2','cat'=>'Depilação','nome'=>'Axila','dur'=>20,'preco'=>25,'ativo'=>true],
            ['id'=>'d3','cat'=>'Depilação','nome'=>'Meia perna','dur'=>30,'preco'=>45,'ativo'=>true],
            ['id'=>'d4','cat'=>'Depilação','nome'=>'Perna inteira','dur'=>45,'preco'=>70,'ativo'=>true],
        ],
        'agendamentos' => [],
        'bloqueios'    => [],   // ['id','data','ini','fim','motivo']  (ini/fim vazios = dia todo)
    ];
}

/** Lê e (opcionalmente) altera o banco com trava de arquivo. */
function db_tx(?callable $fn = null): array {
    if (!is_dir(DATA_DIR)) {
        mkdir(DATA_DIR, 0755, true);
        file_put_contents(DATA_DIR . '/.htaccess', "Require all denied\nDeny from all\n");
        file_put_contents(DATA_DIR . '/index.html', '');
    }
    $fh = fopen(DATA_FILE, 'c+');
    flock($fh, $fn ? LOCK_EX : LOCK_SH);
    $raw = stream_get_contents($fh);
    $db = null;
    if ($raw && str_starts_with($raw, GUARD)) {
        $db = json_decode(substr($raw, strlen(GUARD)), true);
    }
    if (!is_array($db)) {
        $db = default_db();
        if (!$fn) { flock($fh, LOCK_EX); $fn = function (&$d) {}; }
    }
    $db['config'] = array_merge(default_db()['config'], $db['config'] ?? []);
    if ($fn) {
        $fn($db);
        ftruncate($fh, 0); rewind($fh);
        fwrite($fh, GUARD . json_encode($db, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        fflush($fh);
    }
    flock($fh, LOCK_UN); fclose($fh);
    return $db;
}

function hm2min(string $hm): int { [$h, $m] = array_map('intval', explode(':', $hm) + [0, 0]); return $h * 60 + $m; }
function min2hm(int $m): string { return sprintf('%02d:%02d', intdiv($m, 60), $m % 60); }
function uid(): string { return bin2hex(random_bytes(6)); }
function valid_date(string $d): bool { $x = DateTime::createFromFormat('Y-m-d', $d); return $x && $x->format('Y-m-d') === $d; }

/** Horários de início possíveis para um serviço numa data, marcando os livres. */
function slots_for(array $db, string $date, int $dur): array {
    $c = $db['config'];
    if (!valid_date($date)) return [];
    $dow = (int)date('w', strtotime($date));
    if (in_array($dow, array_map('intval', $c['dias_fechado']), true)) return [];

    $busy = [];   // intervalos ocupados [ini, fim, peso]
    foreach ($db['agendamentos'] as $a) {
        if ($a['data'] === $date && $a['status'] !== 'cancelado') {
            $busy[] = [hm2min($a['hora']), hm2min($a['hora']) + (int)$a['dur'], 1];
        }
    }
    $blocks = [];
    foreach ($db['bloqueios'] as $b) {
        if ($b['data'] !== $date) continue;
        if ($b['ini'] === '' || $b['fim'] === '') return [];          // dia inteiro bloqueado
        $blocks[] = [hm2min($b['ini']), hm2min($b['fim'])];
    }
    if ($c['almoco_ini'] !== '' && $c['almoco_fim'] !== '') $blocks[] = [hm2min($c['almoco_ini']), hm2min($c['almoco_fim'])];

    $abre = hm2min($c['abre']); $fecha = hm2min($c['fecha']); $step = max(10, (int)$c['intervalo']);
    $cap = max(1, (int)$c['capacidade']);
    $now = ($date === date('Y-m-d')) ? ((int)date('G') * 60 + (int)date('i') + 30) : -1;
    $out = [];
    for ($t = $abre; $t + $dur <= $fecha; $t += $step) {
        $free = $t > $now;
        foreach ($blocks as [$i, $f]) if ($t < $f && $t + $dur > $i) { $free = false; break; }
        if ($free) {
            // pico de ocupação dentro do intervalo [t, t+dur)
            $points = [$t];
            foreach ($busy as [$i, $f]) if ($i > $t && $i < $t + $dur) $points[] = $i;
            foreach ($points as $p) {
                $n = 0;
                foreach ($busy as [$i, $f]) if ($i <= $p && $f > $p) $n++;
                if ($n >= $cap) { $free = false; break; }
            }
        }
        $out[] = ['hora' => min2hm($t), 'livre' => $free];
    }
    return $out;
}

function public_config(array $db): array {
    $c = $db['config'];
    unset($c['senha_hash']);
    $serv = array_values(array_filter($db['servicos'], fn($s) => !empty($s['ativo'])));
    return ['config' => $c, 'servicos' => $serv];
}

function json_out($data, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function brl($v): string { return 'R$ ' . number_format((float)$v, (fmod((float)$v, 1) ? 2 : 0), ',', '.'); }
