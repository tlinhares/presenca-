<?php
/**
 * Aviso no Telegram quando a foto de alguém falha ao sincronizar com um facial.
 *
 * Roda a cada 5 minutos via crontab. Olha as duas filas de sincronização:
 *  - facial_sync        (restaurante: Entrada/Saída)
 *  - facial_sync_culto  (culto)
 * Cada registro com status 'falha' é avisado UMA vez (tabela alertas_telegram_facial),
 * agrupado por dispositivo numa só mensagem.
 *
 * Configuração no .env: TELEGRAM_BOT_TOKEN e TELEGRAM_CHAT_ID.
 * Sem elas o script só registra no log e sai — não envia nada.
 *
 * NÃO mexe nas filas nem nos dispositivos — só lê e avisa.
 */

date_default_timezone_set('America/Cuiaba');

$logFile = __DIR__ . '/../logs/alerta_falhas_facial_telegram.log';
const JANELA_HORAS = 24;      // só falhas recentes; o histórico antigo não é reavisado
const MAX_NOMES = 15;         // por dispositivo, para a mensagem não ficar gigante

function logAlerta(string $msg): void
{
    global $logFile;
    file_put_contents($logFile, '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n", FILE_APPEND);
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function enviarTelegram(string $token, string $chatId, string $texto): bool
{
    $ch = curl_init("https://api.telegram.org/bot{$token}/sendMessage");
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'chat_id' => $chatId,
            'text' => $texto,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => 'true',
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $erro = curl_error($ch);
    curl_close($ch);
    if ($code !== 200) {
        // a resposta do Telegram não traz o token; o erro de rede também não
        logAlerta("Telegram respondeu HTTP $code " . ($erro ?: substr((string)$resp, 0, 200)));
        return false;
    }
    return true;
}

try {
    require_once __DIR__ . '/../api/conexao.php';

    $token = (string)env('TELEGRAM_BOT_TOKEN', '');
    $chatId = (string)env('TELEGRAM_CHAT_ID', '');
    if ($token === '' || $chatId === '') {
        logAlerta('TELEGRAM_BOT_TOKEN/TELEGRAM_CHAT_ID não configurados no .env — nada enviado.');
        exit(0);
    }

    $sql = "
        SELECT 'facial_sync' AS fila, fs.id, fs.id_dispositivo, fs.data, fs.detalhes, fs.tentativas,
               GREATEST(COALESCE(fs.ultima_tentativa, '1970-01-01'), COALESCE(fs.horario_sync, '1970-01-01')) AS quando,
               u.nome
          FROM facial_sync fs
          LEFT JOIN usuarios u ON u.id = fs.id_usuario
          LEFT JOIN alertas_telegram_facial a ON a.fila = 'facial_sync' AND a.registro_id = fs.id
         WHERE fs.status = 'falha' AND a.registro_id IS NULL
           AND GREATEST(COALESCE(fs.ultima_tentativa, '1970-01-01'), COALESCE(fs.horario_sync, '1970-01-01')) >= NOW() - INTERVAL " . JANELA_HORAS . " HOUR
        UNION ALL
        SELECT 'facial_sync_culto', fc.id, fc.id_dispositivo, fc.data, fc.detalhes, fc.tentativas,
               COALESCE(fc.ultima_tentativa, fc.data_cadastro), u.nome
          FROM facial_sync_culto fc
          LEFT JOIN usuarios u ON u.id = fc.id_usuario
          LEFT JOIN alertas_telegram_facial a ON a.fila = 'facial_sync_culto' AND a.registro_id = fc.id
         WHERE fc.status = 'falha' AND a.registro_id IS NULL
           AND COALESCE(fc.ultima_tentativa, fc.data_cadastro) >= NOW() - INTERVAL " . JANELA_HORAS . " HOUR
         ORDER BY quando";
    $rs = $conn->query($sql);
    if (!$rs) {
        throw new RuntimeException('Erro na consulta: ' . $conn->error);
    }
    if ($rs->num_rows === 0) {
        exit(0);
    }

    $dispositivos = [];
    $r = $conn->query('SELECT id, nome, tipo_dispositivo, ip FROM dispositivos_faciais');
    while ($d = $r->fetch_assoc()) {
        $dispositivos[(int)$d['id']] = $d;
    }

    $porDispositivo = [];
    while ($f = $rs->fetch_assoc()) {
        $porDispositivo[(int)$f['id_dispositivo']][] = $f;
    }

    $marcar = $conn->prepare('INSERT IGNORE INTO alertas_telegram_facial (fila, registro_id, enviado_em) VALUES (?, ?, NOW())');
    foreach ($porDispositivo as $idDisp => $falhas) {
        $d = $dispositivos[$idDisp] ?? ['nome' => "#$idDisp", 'tipo_dispositivo' => '', 'ip' => '?'];
        $linhas = [];
        foreach (array_slice($falhas, 0, MAX_NOMES) as $f) {
            $motivo = trim(preg_replace('/\s+/', ' ', (string)$f['detalhes']));
            $linhas[] = '• ' . h($f['nome'] ?: 'usuário ' . $f['id']) . ($motivo !== '' ? ' — ' . h(mb_substr($motivo, 0, 120)) : '');
        }
        if (count($falhas) > MAX_NOMES) {
            $linhas[] = '… e mais ' . (count($falhas) - MAX_NOMES);
        }
        $texto = "⚠️ <b>Presença: falha ao enviar foto ao facial</b>\n"
            . 'Dispositivo: <b>' . h($d['nome']) . '</b> (' . h($d['tipo_dispositivo']) . ', ' . h($d['ip']) . ")\n"
            . count($falhas) . ' falha(s):' . "\n" . implode("\n", $linhas) . "\n\n"
            . 'Detalhes no painel: Presença Facial.';

        if (enviarTelegram($token, $chatId, $texto)) {
            foreach ($falhas as $f) {
                $id = (int)$f['id'];
                $marcar->bind_param('si', $f['fila'], $id);
                $marcar->execute();
            }
            logAlerta('Avisado: dispositivo ' . $d['nome'] . ' — ' . count($falhas) . ' falha(s).');
        }
        // se o envio falhou, não marca: tenta de novo na próxima rodada
    }
} catch (Throwable $e) {
    logAlerta('ERRO: ' . $e->getMessage());
    exit(1);
}
