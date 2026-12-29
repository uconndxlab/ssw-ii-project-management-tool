<?php

namespace App\Support\Reports;

use App\Support\Reports\Contracts\ReportModule;

class ReportPageLayout
{
    public const PORTRAIT = 'portrait';

    public const LANDSCAPE = 'landscape';

    /**
     * Layout settings a module's blocks can have; the title page has none.
     */
    public static function supports(ReportModule $module): bool
    {
        return $module->key() !== 'title_page';
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{orientation: string, share_page: bool}|array{}
     */
    public static function sanitize(ReportModule $module, array $config): array
    {
        if (! self::supports($module)) {
            return [];
        }

        $orientation = $config['orientation'] ?? null;
        if ($orientation !== self::PORTRAIT && $orientation !== self::LANDSCAPE) {
            $orientation = $module->orientation();
        }

        return [
            'orientation' => $orientation,
            'share_page' => array_key_exists('share_page', $config)
                ? filter_var($config['share_page'], FILTER_VALIDATE_BOOLEAN) === true
                : $module->sharesPageByDefault(),
        ];
    }
}
