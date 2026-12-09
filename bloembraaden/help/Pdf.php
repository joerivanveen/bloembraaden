<?php
declare(strict_types=1);

namespace Bloembraaden;

/**
 * Creates pdf documents from html using dompdf, which is only loaded when a pdf is actually made
 * @since 0.32.2
 */
class Pdf
{
    /**
     * @param string $html the complete html document to render
     * @param string $instance_domain remote resources (images) are allowed from this domain
     * @return string the pdf
     * @throws \Exception when the pdf could not be rendered
     */
    public static function fromHtml(string $html, string $instance_domain): string
    {
        // load dompdf only here, it is big and seldom needed
        require_once CORE . 'help/dompdf/autoload.inc.php';
        $temp_dir = sys_get_temp_dir();
        // downloaded (google) fonts are stored and reused from here, dompdf’s own fonts folder is not writable
        $font_dir = "$temp_dir/bloembraaden-dompdf-fonts";
        if (false === is_dir($font_dir) && false === @mkdir($font_dir, 0700, true) && false === is_dir($font_dir)) {
            throw new \Exception("Could not create font folder $font_dir");
        }
        $options = new \Dompdf\Options();
        $options->setIsRemoteEnabled(true);
        // dompdf refuses stylesheets, fonts and images from other hosts
        $options->setAllowedRemoteHosts(array(
            $instance_domain,
            parse_url(Setup::$CDNROOT, PHP_URL_HOST),
            'fonts.googleapis.com',
            'fonts.gstatic.com',
        ));
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultPaperSize('A4');
        $options->setTempDir($temp_dir);
        $options->setFontDir($font_dir);
        $options->setFontCache($font_dir);
        $options->setChroot(CORE);
        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->render();
        $pdf = $dompdf->output();
        if (null === $pdf || !str_starts_with($pdf, '%PDF')) {
            throw new \Exception('Dompdf did not return a pdf');
        }

        return $pdf;
    }
}
