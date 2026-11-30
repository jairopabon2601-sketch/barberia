<?php

/*
 * Genera los íconos de la PWA (poste de barbero) con GD.
 * Uso: php scripts/generate-icons.php
 */
$root = dirname(__DIR__).'/public';
$S = 1024; // se dibuja grande y se reduce (suavizado)

function hex(string $h): array
{
    return [hexdec(substr($h, 1, 2)), hexdec(substr($h, 3, 2)), hexdec(substr($h, 5, 2))];
}

/** Dibuja el ícono. $scale = tamaño del poste relativo al lienzo; $rounded = esquinas redondeadas transparentes. */
function draw(int $S, float $scale, bool $rounded): GdImage
{
    [$bgR, $bgG, $bgB] = hex('#0a0c0b');
    [$limeR, $limeG, $limeB] = hex('#c6f432');
    [$whR, $whG, $whB] = hex('#f1f3ec');
    [$dkR, $dkG, $dkB] = hex('#2b302d');

    $img = imagecreatetruecolor($S, $S);
    imagealphablending($img, false);
    imagesavealpha($img, true);
    $clear = imagecolorallocatealpha($img, 0, 0, 0, 127);
    imagefill($img, 0, 0, $clear);

    $bg = imagecolorallocate($img, $bgR, $bgG, $bgB);
    $lime = imagecolorallocate($img, $limeR, $limeG, $limeB);
    $white = imagecolorallocate($img, $whR, $whG, $whB);
    $dark = imagecolorallocate($img, $dkR, $dkG, $dkB);

    // fondo
    if ($rounded) {
        $r = (int) ($S * 0.22);
        imagefilledrectangle($img, $r, 0, $S - $r, $S, $bg);
        imagefilledrectangle($img, 0, $r, $S, $S - $r, $bg);
        foreach ([[$r, $r], [$S - $r, $r], [$r, $S - $r], [$S - $r, $S - $r]] as [$cx, $cy]) {
            imagefilledellipse($img, $cx, $cy, $r * 2, $r * 2, $bg);
        }
    } else {
        imagefilledrectangle($img, 0, 0, $S, $S, $bg);
    }

    // poste: cápsula vertical centrada con franjas diagonales
    $h = $S * $scale;
    $w = $h * 0.36;
    $cx = $S / 2;
    $top = ($S - $h) / 2 + $h * 0.10;
    $bottom = ($S + $h) / 2 - $h * 0.10;
    $left = $cx - $w / 2;
    $right = $cx + $w / 2;
    $rad = $w / 2;
    $band = $w * 0.62;

    for ($y = (int) $top; $y <= (int) $bottom; $y++) {
        for ($x = (int) $left; $x <= (int) $right; $x++) {
            // dentro de la cápsula (rectángulo con extremos semicirculares)
            $inside = true;
            if ($y < $top + $rad) {
                $inside = (($x - $cx) ** 2 + ($y - ($top + $rad)) ** 2) <= $rad ** 2;
            } elseif ($y > $bottom - $rad) {
                $inside = (($x - $cx) ** 2 + ($y - ($bottom - $rad)) ** 2) <= $rad ** 2;
            }
            if (! $inside) {
                continue;
            }
            $k = (int) floor((($x - $left) + ($y - $top)) / $band) % 3;
            imagesetpixel($img, $x, $y, [$lime, $white, $dark][$k]);
        }
    }

    // tapas del poste
    $capH = $h * 0.07;
    $capW = $w * 1.18;
    imagefilledrectangle($img, (int) ($cx - $capW / 2), (int) ($top - $capH * 0.4), (int) ($cx + $capW / 2), (int) ($top + $capH * 0.6), $lime);
    imagefilledrectangle($img, (int) ($cx - $capW / 2), (int) ($bottom - $capH * 0.6), (int) ($cx + $capW / 2), (int) ($bottom + $capH * 0.4), $lime);

    return $img;
}

function save(GdImage $big, int $size, string $path): void
{
    $out = imagecreatetruecolor($size, $size);
    imagealphablending($out, false);
    imagesavealpha($out, true);
    imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
    imagecopyresampled($out, $big, 0, 0, 0, 0, $size, $size, imagesx($big), imagesy($big));
    imagepng($out, $path, 9);
    echo "$path ({$size}x{$size})\n";
}

$any = draw($S, 0.74, true);
save($any, 192, "$root/icons/icon-192.png");
save($any, 512, "$root/icons/icon-512.png");

$maskable = draw($S, 0.56, false); // el contenido cabe en la zona segura (80% central)
save($maskable, 512, "$root/icons/icon-maskable-512.png");

$apple = draw($S, 0.62, false); // iOS aplica sus propias esquinas
save($apple, 180, "$root/apple-touch-icon.png");
