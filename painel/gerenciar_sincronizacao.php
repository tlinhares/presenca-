<?php
// painel/gerenciar_sincronizacao.php
// DESCONTINUADO (09/12/2026): dependia de inc/funcoes.php e inc/header.php, que não existem
// (dava erro 500). A sincronização facial é feita em painel/presenca_facial.php.
session_start();
include_once(__DIR__ . '/../auth/verifica_sessao.php');
require_once __DIR__ . '/../core/services/MenuPermissaoService.php';
MenuPermissaoService::exigirAdmin();
header('Location: ' . MenuPermissaoService::ajustarUrl('/painel/presenca_facial.php'));
exit;
