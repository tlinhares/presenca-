<?php
/**
 * Script para limpar tokens de senha expirados
 * Pode ser executado via cron job (a cada 6 horas): 0 0,6,12,18 * * * /usr/bin/php /var/www/html/presenca/limpar_tokens_expirados.php
 */

require_once __DIR__ . '/api/conexao.php';

$sql = "DELETE FROM tokens_senha WHERE expiracao < NOW()";
$result = $conn->query($sql);

if ($result) {
    $linhasAfetadas = $conn->affected_rows;
    echo "Tokens expirados removidos: {$linhasAfetadas}\n";
} else {
    echo "Erro ao limpar tokens expirados: " . $conn->error . "\n";
}

$conn->close();
?>