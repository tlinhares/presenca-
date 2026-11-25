<?php
/**
 * Helpers de imagem.
 *
 * normalizar_foto_base64(): prepara fotos de cadastro para os dispositivos
 * faciais Intelbras. Faz duas coisas:
 *
 * 1. Corrige a orientação EXIF de fotos JPEG vindas de celular. Câmeras
 *    gravam os pixels "deitados" + uma tag EXIF Orientation dizendo como
 *    exibir. Navegadores respeitam a tag (foto aparece certa), mas os
 *    dispositivos faciais recebem os pixels crus — rosto de lado =
 *    detecção falha e o aparelho recusa a foto ("foto falhou" no sync).
 *
 * 2. Redimensiona fotos grandes. Os faciais rejeitam fotos acima das
 *    especificações com "Batch Process Error" (caso Sergio Cayres,
 *    25/11/2026: 1280x1707/435KB recusada todo dia; 600x800/78KB aceita).
 *    Limite aplicado: maior lado <= MAX_LADO px e re-encode JPEG q85
 *    quando passar de MAX_BYTES.
 *
 * Em qualquer falha (formato não suportado, GD indisponível), devolve o
 * base64 original sem mexer — nunca quebra o fluxo de upload.
 *
 * @param string $b64 imagem em base64 SEM o prefixo "data:image/...;base64,"
 * @return string base64 normalizado (ou o original, se não precisou/conseguiu)
 */
function normalizar_foto_base64(string $b64): string
{
    $MAX_LADO  = 800;          // maior dimensão aceita pelos faciais
    $MAX_BYTES = 150 * 1024;   // acima disso, re-encoda mesmo sem redimensionar

    if ($b64 === '' || !function_exists('imagecreatefromstring')) {
        return $b64;
    }

    $bin = base64_decode($b64, true);
    if ($bin === false || strlen($bin) < 64) {
        return $b64;
    }

    $info = @getimagesizefromstring($bin);
    $mime = $info['mime'] ?? '';
    if (!$info || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        return $b64;
    }

    // Orientação EXIF (só JPEG carrega a tag).
    // exif_read_data exige arquivo/stream — usa wrapper em memória.
    $orientation = 1;
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($bin));
        $orientation = (int) ($exif['Orientation'] ?? 1);
        if ($orientation < 1 || $orientation > 8) {
            $orientation = 1;
        }
    }

    $precisa_rotacao = ($orientation > 1);
    $w = (int) $info[0];
    $h = (int) $info[1];
    // Nas orientações 5-8 a imagem final troca largura/altura.
    $w_final = ($orientation >= 5) ? $h : $w;
    $h_final = ($orientation >= 5) ? $w : $h;
    $precisa_resize = (max($w_final, $h_final) > $MAX_LADO);
    $precisa_reencode = (strlen($bin) > $MAX_BYTES) || ($mime !== 'image/jpeg');

    if (!$precisa_rotacao && !$precisa_resize && !$precisa_reencode) {
        return $b64; // já está dentro das especificações
    }

    $img = @imagecreatefromstring($bin);
    if (!$img) {
        return $b64;
    }

    // Espelhamentos (2,4,5,7) e rotações (3,6,8).
    // imagerotate: ângulo positivo = anti-horário.
    switch ($orientation) {
        case 2: imageflip($img, IMG_FLIP_HORIZONTAL); break;
        case 3: $img = imagerotate($img, 180, 0); break;
        case 4: imageflip($img, IMG_FLIP_VERTICAL); break;
        case 5: imageflip($img, IMG_FLIP_HORIZONTAL); $img = imagerotate($img, -90, 0); break;
        case 6: $img = imagerotate($img, -90, 0); break;
        case 7: imageflip($img, IMG_FLIP_HORIZONTAL); $img = imagerotate($img, 90, 0); break;
        case 8: $img = imagerotate($img, 90, 0); break;
    }
    if (!$img) {
        return $b64;
    }

    // Redimensiona mantendo proporção (maior lado = MAX_LADO).
    $w_atual = imagesx($img);
    $h_atual = imagesy($img);
    if (max($w_atual, $h_atual) > $MAX_LADO) {
        $escala = $MAX_LADO / max($w_atual, $h_atual);
        $nw = max(1, (int) round($w_atual * $escala));
        $nh = max(1, (int) round($h_atual * $escala));
        $redim = imagecreatetruecolor($nw, $nh);
        // Fundo branco (PNG/WebP com transparência viram JPEG).
        imagefill($redim, 0, 0, imagecolorallocate($redim, 255, 255, 255));
        imagecopyresampled($redim, $img, 0, 0, 0, 0, $nw, $nh, $w_atual, $h_atual);
        imagedestroy($img);
        $img = $redim;
    }

    ob_start();
    $ok = imagejpeg($img, null, 85); // re-encode remove o EXIF
    $novo = ob_get_clean();
    imagedestroy($img);

    return ($ok && $novo !== false && $novo !== '') ? base64_encode($novo) : $b64;
}
