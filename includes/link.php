<?php
// includes/link.php — endereço digitado por alguém do time (tarefa, material, comprovante).

/**
 * Endereço pronto para guardar e abrir: '' quando vazio, com https:// quando a pessoa digitou só o domínio,
 * null quando não é um endereço da web.
 */
function linkWeb($texto): ?string {
    $l = trim((string)$texto);
    if ($l === '') return '';
    if (!preg_match('#^[a-z][a-z0-9+.-]*:#i', $l) && preg_match('#^[a-z0-9-]+(\.[a-z0-9-]+)+([/?\#]|$)#i', $l)) $l = 'https://' . $l;
    return preg_match('#^https?://[^\s<>"]+$#i', $l) ? $l : null;
}
