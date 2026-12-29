<?php

declare(strict_types=1);

namespace App\Mail\Support;

class AltabrumaEmailLayout
{
    public static function render(
        string $title,
        string $bodyHtml,
        ?string $eyebrow = null,
        ?string $ctaLabel = null,
        ?string $ctaUrl = null,
        ?string $footerNote = null,
    ): string {
        $safeTitle = e($title);
        $safeEyebrow = $eyebrow ? e($eyebrow) : null;
        $frontendUrl = rtrim((string) config('app.frontend_url', env('FRONTEND_URL', 'https://altabrumacafe.com')), '/');
        $year = date('Y');

        $eyebrowBlock = $safeEyebrow
            ? "<p style=\"margin:0 0 10px 0;font-size:11px;letter-spacing:2px;text-transform:uppercase;color:#D0AC54;font-weight:600;\">{$safeEyebrow}</p>"
            : '';

        $ctaBlock = '';
        if ($ctaLabel && $ctaUrl) {
            $safeLabel = e($ctaLabel);
            $safeUrl = e($ctaUrl);
            $ctaBlock = <<<HTML
            <table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:28px 0 8px 0;">
              <tr>
                <td style="border-radius:6px;background-color:#D0AC54;">
                  <a href="{$safeUrl}" target="_blank" rel="noopener noreferrer"
                     style="display:inline-block;padding:13px 26px;font-size:12px;font-weight:700;letter-spacing:1.6px;text-transform:uppercase;color:#171617;text-decoration:none;border-radius:6px;">
                    {$safeLabel}
                  </a>
                </td>
              </tr>
            </table>
            HTML;
        }

        $extraFooter = $footerNote
            ? '<p style="margin:0 0 8px 0;font-size:12px;line-height:1.5;color:#9b8f80;">' . e($footerNote) . '</p>'
            : '';

        return <<<HTML
        <!DOCTYPE html>
        <html lang="es">
        <head>
          <meta charset="UTF-8">
          <meta name="viewport" content="width=device-width, initial-scale=1.0">
          <title>{$safeTitle}</title>
        </head>
        <body style="margin:0;padding:0;background-color:#121112;color:#e6e1df;font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;">
          <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#121112;padding:32px 16px;">
            <tr>
              <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:600px;background-color:#1E1D1E;border:1px solid #35302c;border-radius:12px;overflow:hidden;">
                  <!-- Línea superior dorada -->
                  <tr>
                    <td style="height:3px;background-color:#D0AC54;font-size:0;line-height:0;">&nbsp;</td>
                  </tr>
                  <!-- Cabecera ALTABRUMA -->
                  <tr>
                    <td style="padding:28px 32px 20px 32px;text-align:center;border-bottom:1px solid #2c2927;">
                      <a href="{$frontendUrl}" target="_blank" rel="noopener noreferrer" style="text-decoration:none;">
                        <span style="display:block;font-family:Georgia,'Times New Roman',serif;font-size:24px;letter-spacing:4px;color:#D0AC54;font-weight:600;">ALTABRUMA</span>
                        <span style="display:block;margin-top:4px;font-size:10px;letter-spacing:3px;text-transform:uppercase;color:#9b8f80;">Café de Estricta Altura</span>
                      </a>
                    </td>
                  </tr>
                  <!-- Contenido principal -->
                  <tr>
                    <td style="padding:32px;">
                      {$eyebrowBlock}
                      <h1 style="margin:0 0 18px 0;font-family:Georgia,'Times New Roman',serif;font-size:24px;font-weight:400;line-height:1.3;color:#f4f0ed;">
                        {$safeTitle}
                      </h1>
                      <div style="font-size:14px;line-height:1.65;color:#d2c4b4;">
                        {$bodyHtml}
                      </div>
                      {$ctaBlock}
                    </td>
                  </tr>
                  <!-- Pie de correo -->
                  <tr>
                    <td style="padding:20px 32px 26px 32px;background-color:#171617;border-top:1px solid #2c2927;text-align:center;">
                      {$extraFooter}
                      <p style="margin:0;font-size:11px;color:#7a726a;">
                        &copy; {$year} ALTABRUMA &middot; Jaltenango, Chiapas &middot;
                        <a href="{$frontendUrl}" style="color:#D0AC54;text-decoration:none;">altabrumacafe.com</a>
                      </p>
                    </td>
                  </tr>
                </table>
              </td>
            </tr>
          </table>
        </body>
        </html>
        HTML;
    }
}
