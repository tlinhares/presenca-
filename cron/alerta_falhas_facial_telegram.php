<?php
/**
 * Aviso no Telegram quando a foto de alguém falha ao sincronizar com um facial.
 *
 * Roda a cada 5 minutos via crontab. Olha as duas filas de sincronização:
 *  - facial_sync        (restaurante: Entrada/Saída)
 *  - facial_sync_culto  (culto)
 * Segue o padrão do grupo "Alertas Infra AOM" (notificacoes-telegram.md):
 *  🔴 PRESENCA | <dispositivo>  — falhas novas, cada registro avisado UMA vez
 *  🟢 PRESENCA | <dispositivo>  — registros avisados que depois sincronizaram
 * Uma mensagem por dispositivo e por execução (anti-tempestade); o controle
 * fica na tabela alertas_telegram_facial.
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
const ORIGEM = 'PRESENCA';

function logAlerta(string $msg): void
{
    global $logFile;
    file_put_contents($logFile, '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n", FILE_APPEND);
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Formato: "<emoji> <b>ORIGEM</b> | HOST\nmensagem\n<code>detalhe</code>" */
function enviarTelegram(string $token, string $chatId, string $emoji, string $host, string $mensagem, string $detalhe = ''): bool
{
    $texto = $emoji . ' <b>' . ORIGEM . '</b> | ' . h($host) . "\n" . h($mensagem);
    if ($detalhe !== '') {
        $texto .= "\n<code>" . h($detalhe) . '</code>';
    }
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

function nomeHost(array $dispositivos, int $id): string
{
    $d = $dispositivos[$id] ?? null;
    return $d ? "{$d['nome']} ({$d['tipo_dispositivo']}, {$d['ip']})" : "dispositivo #$id";
}

function listaNomes(array $registros, callable $linha): string
{
    $linhas = array_map($linha, array_slice($registros, 0, MAX_NOMES));
    if (count($registros) > MAX_NOMES) {
        $linhas[] = '… e mais ' . (count($registros) - MAX_NOMES);
    }
    return implode("\n", $linhas);
}

try {
    require_once __DIR__ . '/../api/conexao.php';

    $token = (string)env('TELEGRAM_BOT_TOKEN', '');
    $chatId = (string)env('TELEGRAM_CHAT_ID', '');
    if ($token === '' || $chatId === '') {
        logAlerta('TELEGRAM_BOT_TOKEN/TELEGRAM_CHAT_ID não configurados no .env — nada enviado.');
        exit(0);
    }

    $dispositivos = [];
    $r = $conn->query('SELECT id, nome, tipo_dispositivo, ip FROM dispositivos_faciais');
    while ($d = $r->fetch_assoc()) {
        $dispositivos[(int)$d['id']] = $d;
    }

    // 1) Falhas novas (🔴)
    $sql = "
        SELECT 'facial_sync' AS fila, fs.id, fs.id_dispositivo, fs.detalhes,
               GREATEST(COALESCE(fs.ultima_tentativa, '1970-01-01'), COALESCE(fs.horario_sync, '1970-01-01')) AS quando,
               u.nome
          FROM facial_sync fs
          LEFT JOIN usuarios u ON u.id = fs.id_usuario
          LEFT JOIN alertas_telegram_facial a ON a.fila = 'facial_sync' AND a.registro_id = fs.id
         WHERE fs.status = 'falha' AND a.registro_id IS NULL
           AND GREATEST(COALESCE(fs.ultima_tentativa, '1970-01-01'), COALESCE(fs.horario_sync, '1970-01-01')) >= NOW() - INTERVAL " . JANELA_HORAS . " HOUR
        UNION ALL
        SELECT 'facial_sync_culto', fc.id, fc.id_dispositivo, fc.detalhes,
               COALESCE(fc.ultima_tentativa, fc.data_cadastro), u.nome
          FROM facial_sync_culto fc
          LEFT JOIN usuarios u ON u.id = fc.id_usuario
          LEFT JOIN alertas_telegram_facial a ON a.fila = 'facial_sync_culto' AND a.registro_id = fc.id
         WHERE fc.status = 'falha' AND a.registro_id IS NULL
           AND COALESCE(fc.ultima_tentativa, fc.data_cadastro) >= NOW() - INTERVAL " . JANELA_HORAS . " HOUR
         ORDER BY quando";
    $rs = $conn->query($sql);
    if (!$rs) {
        throw new RuntimeException('Erro na consulta de falhas: ' . $conn->error);
    }
    $falhasPorDisp = [];
    while ($f = $rs->fetch_assoc()) {
        $falhasPorDisp[(int)$f['id_dispositivo']][] = $f;
    }

    $marcar = $conn->prepare('INSERT IGNORE INTO alertas_telegram_facial (fila, registro_id, enviado_em) VALUES (?, ?, NOW())');
    foreach ($falhasPorDisp as $idDisp => $falhas) {
        $host = nomeHost($dispositivos, $idDisp);
        $detalhe = listaNomes($falhas, function ($f) {
            $motivo = trim(preg_replace('/\s+/', ' ', (string)$f['detalhes']));
            return ($f['nome'] ?: 'usuário ' . $f['id']) . ($motivo !== '' ? ' — ' . mb_substr($motivo, 0, 120) : '');
        });
        if (enviarTelegram($token, $chatId, '🔴', $host, count($falhas) . ' foto(s) falharam ao sincronizar com o facial', $detalhe)) {
            foreach ($falhas as $f) {
                $id = (int)$f['id'];
                $marcar->bind_param('si', $f['fila'], $id);
                $marcar->execute();
            }
            logAlerta("Falha avisada: $host — " . count($falhas) . ' registro(s).');
        }
        // se o envio falhou, não marca: tenta de novo na próxima rodada
    }

    // 2) Recuperações (🟢): avisados antes e que agora estão sincronizados
    $sql = "
        SELECT a.fila, a.registro_id, fs.id_dispositivo, u.nome
          FROM alertas_telegram_facial a
          JOIN facial_sync fs ON a.fila = 'facial_sync' AND fs.id = a.registro_id
          LEFT JOIN usuarios u ON u.id = fs.id_usuario
         WHERE a.resolvido_em IS NULL AND fs.status = 'sincronizado'
        UNION ALL
        SELECT a.fila, a.registro_id, fc.id_dispositivo, u.nome
          FROM alertas_telegram_facial a
          JOIN facial_sync_culto fc ON a.fila = 'facial_sync_culto' AND fc.id = a.registro_id
          LEFT JOIN usuarios u ON u.id = fc.id_usuario
         WHERE a.resolvido_em IS NULL AND fc.status = 'sincronizado'";
    $rs = $conn->query($sql);
    if (!$rs) {
        throw new RuntimeException('Erro na consulta de recuperações: ' . $conn->error);
    }
    $okPorDisp = [];
    while ($f = $rs->fetch_assoc()) {
        $okPorDisp[(int)$f['id_dispositivo']][] = $f;
    }

    $resolver = $conn->prepare('UPDATE alertas_telegram_facial SET resolvido_em = NOW() WHERE fila = ? AND registro_id = ?');
    foreach ($okPorDisp as $idDisp => $oks) {
        $host = nomeHost($dispositivos, $idDisp);
        $detalhe = listaNomes($oks, fn($f) => $f['nome'] ?: 'usuário ' . $f['registro_id']);
        if (enviarTelegram($token, $chatId, '🟢', $host, count($oks) . ' foto(s) sincronizadas após falha', $detalhe)) {
            foreach ($oks as $f) {
                $id = (int)$f['registro_id'];
                $resolver->bind_param('si', $f['fila'], $id);
                $resolver->execute();
            }
            logAlerta("Recuperação avisada: $host — " . count($oks) . ' registro(s).');
        }
    }
} catch (Throwable $e) {
    logAlerta('ERRO: ' . $e->getMessage());
    exit(1);
}
