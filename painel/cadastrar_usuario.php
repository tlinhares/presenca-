<?php
// painel/cadastrar_usuario.php
// DESCONTINUADO (09/12/2026): o cadastro passou para painel/usuarios.php ("Novo Usuário").
session_start();
include_once(__DIR__ . '/../auth/verifica_sessao.php');
require_once __DIR__ . '/../core/services/MenuPermissaoService.php';
MenuPermissaoService::exigirAdmin();
header('Location: ' . MenuPermissaoService::ajustarUrl('/painel/usuarios.php'));
exit;
