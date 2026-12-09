<?php
// api/usuarios/cadastrar.php
// DESCONTINUADO (09/12/2026): este endpoint nunca funcionou (erro de sintaxe, gravava hash
// antigo incompatível com o login e não informava id_valor, que é obrigatório).
// O cadastro de usuários é feito por api/usuarios/salvar.php (tela painel/usuarios.php).
header('Content-Type: application/json; charset=UTF-8');
session_start();

require_once __DIR__ . '/../../core/services/MenuPermissaoService.php';
MenuPermissaoService::exigirAdmin();

http_response_code(410);
echo json_encode([
    'status'   => 'erro',
    'mensagem' => 'Cadastro movido para a tela Usuários (painel/usuarios.php).',
]);
