<?php
// PWA: manifest, ícones, tags, service worker sem cache e link do cliente sem instalação. Só CLI.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$r = dirname(__DIR__);
$ok = 0; $falhou = 0;
function vale($nome, $cond) { global $ok, $falhou; if ($cond) $ok++; else { $falhou++; echo "FALHOU: $nome\n"; } }
$ler = function ($f) use ($r) { return (string)file_get_contents("$r/$f"); };

$m = json_decode($ler('manifest.json'), true);
vale('manifest é JSON', is_array($m));
foreach ($m['icons'] ?? [] as $i) {
    $f = $r . $i['src']; $t = is_file($f) ? getimagesize($f) : false;
    vale("ícone {$i['src']} existe no tamanho declarado", $t && "{$t[0]}x{$t[1]}" === $i['sizes']);
}
foreach (['icon-72', 'favicon-32'] as $n) vale("$n existe", is_file("$r/assets/$n.png"));

require "$r/includes/pwa.php";
ob_start(); pwaHead(); $h = ob_get_clean();
foreach (['rel="manifest"', 'apple-touch-icon', 'apple-mobile-web-app-capable', 'theme-color', 'rel="icon"', "action: 'unsubscribe'"] as $t) vale("head tem $t", strpos($h, $t) !== false);
preg_match_all("/setItem\(([^)]*)\)/", $h, $g);
vale('único dado gravado é o "Agora não"', $g[1] === ["'md_instalar', 'nao'"]);
vale('manifest sem trava de orientação e com maskable separado', !isset($m['orientation']) && !array_filter($m['icons'], function ($i) { return $i['purpose'] === 'any maskable'; }));
vale('favicon.svg existe', is_file("$r/assets/favicon.svg"));

$sw = $ler('sw.js');
vale('SW sem fetch nem Cache API', !preg_match("/addEventListener\(\s*['\"]fetch['\"]|onfetch|caches\.|cache\.(put|add)/", $sw));

foreach (['report.php', 'includes/client_report.php', 'includes/event_report_html.php'] as $f)
    vale("link do cliente sem instalação: $f", !preg_match('/echoThemeAssets|pwaHead|manifest\.json|apple-mobile-web-app/', $ler($f)));

foreach (array_merge(glob("$r/*.php"), glob("$r/admin/*.php")) as $f) {
    $s = file_get_contents($f);
    if (strpos($s, 'echoThemeAssets(') === false) continue;
    vale('viewport-fit=cover em ' . basename($f), strpos($s, 'viewport-fit=cover') !== false);
}
vale('.htaccess não bloqueia assets nem manifest', !preg_match('/RewriteRule \^\([^)]*(assets|manifest)/', $ler('.htaccess')));

echo "$ok passou, $falhou falhou\n";
exit($falhou ? 1 : 0);
