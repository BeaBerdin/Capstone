<?php

namespace App\Support;

use App\Models\Certificate;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\ByteMatrix;
use BaconQrCode\Encoder\Encoder;

/**
 * The QR code printed on every certificate (page and PDF). It opens the
 * public verification page for that certificate number, which shows at once
 * whether the certificate is VERIFIED or NOT VALID. No login is needed and
 * no private data (email etc.) is in the code or on the page.
 *
 * Uses bacon/bacon-qr-code (already installed with Laravel Fortify), so no
 * new dependency. The PDF gets a PNG drawn with GD (most reliable in
 * Dompdf), the web page an SVG.
 */
final class CertificateQr
{
    /** Light modules around the code, as the QR standard requires. */
    private const QUIET_ZONE = 4;

    /** The public verification address for this certificate. */
    public static function url(Certificate $certificate): string
    {
        return route('certificates.verify', ['number' => (string) $certificate->certificate_number]);
    }

    /** Inline SVG markup for the web page. */
    public static function svg(Certificate $certificate, int $size = 120): string
    {
        $matrix = self::matrix(self::url($certificate));
        $width = $matrix->getWidth();
        $total = $width + 2 * self::QUIET_ZONE;

        $path = '';
        for ($y = 0; $y < $width; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if ($matrix->get($x, $y) === 1) {
                    $path .= 'M'.($x + self::QUIET_ZONE).' '.($y + self::QUIET_ZONE).'h1v1h-1z';
                }
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$total.' '.$total.'" width="'.$size.'" height="'.$size.'"'
            .' shape-rendering="crispEdges" role="img" aria-label="QR code to verify this certificate">'
            .'<rect width="100%" height="100%" fill="#ffffff"/><path fill="#111827" d="'.$path.'"/></svg>';
    }

    /** A PNG data URI for the PDF (falls back to SVG when GD is missing). */
    public static function pngDataUri(Certificate $certificate, int $moduleSize = 6): string
    {
        if (! function_exists('imagecreatetruecolor')) {
            return 'data:image/svg+xml;base64,'.base64_encode(self::svg($certificate));
        }

        $matrix = self::matrix(self::url($certificate));
        $width = $matrix->getWidth();
        $pixels = ($width + 2 * self::QUIET_ZONE) * $moduleSize;

        $image = imagecreatetruecolor($pixels, $pixels);
        $white = imagecolorallocate($image, 255, 255, 255);
        $dark = imagecolorallocate($image, 17, 24, 39);
        imagefill($image, 0, 0, $white);

        for ($y = 0; $y < $width; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if ($matrix->get($x, $y) === 1) {
                    $left = ($x + self::QUIET_ZONE) * $moduleSize;
                    $top = ($y + self::QUIET_ZONE) * $moduleSize;
                    imagefilledrectangle($image, $left, $top, $left + $moduleSize - 1, $top + $moduleSize - 1, $dark);
                }
            }
        }

        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        imagedestroy($image);

        return 'data:image/png;base64,'.base64_encode($png);
    }

    private static function matrix(string $text): ByteMatrix
    {
        return Encoder::encode($text, ErrorCorrectionLevel::M(), Encoder::DEFAULT_BYTE_MODE_ENCODING, null, false)->getMatrix();
    }
}
