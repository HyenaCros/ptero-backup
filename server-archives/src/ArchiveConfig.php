<?php

declare(strict_types=1);

namespace ServerArchives;

use Closure;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Field;
use Pterodactyl\Services\Extensions\ExtensionSettings;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

final class ArchiveConfig
{
    private static function defaults(): array
    {
        return [
            'root' => getenv('SERVER_ARCHIVES_ROOT') ?: '/archives',
            'key' => getenv('SERVER_ARCHIVES_KEY') ?: null,
            'max_import' => (int) (getenv('SERVER_ARCHIVES_MAX_IMPORT') ?: 107374182400),
            'max_expanded' => (int) (getenv('SERVER_ARCHIVES_MAX_EXPANDED') ?: 107374182400),
            'allow_delete' => getenv('SERVER_ARCHIVES_ALLOW_DELETE') === '1',
            'allow_http' => false,
            'require_archive' => getenv('SERVER_ARCHIVES_REQUIRE_ARCHIVE') === '1',
        ];
    }

    public static function values(): array
    {
        // Offline recovery has no Laravel bootstrap. Workers must see saves made since boot.
        $saved = class_exists(ExtensionSettings::class) ? (new ExtensionSettings('server-archives'))->all() : [];

        return $saved + self::defaults();
    }

    public static function diagnostics(bool $probe): array
    {
        $values = self::values();
        $report = LocalArchiveStorage::inspectDirectory($values['root'], $probe);
        $report['key_valid'] = strlen((string) base64_decode((string) $values['key'], true)) === 32;
        if (! $report['key_valid']) {
            $report['errors'][] = 'Archive encryption key is missing or invalid. Set the original 32-byte Base64 key in extension settings.';
        }
        if ($report['free'] === null && $report['writable'] === true) {
            $report['errors'][] = 'Free space could not be determined. Archive creation requires a free-space check.';
        } elseif ($report['free'] !== null && $report['free'] <= 67108864) {
            $report['errors'][] = 'Archive creation needs more than 64 MiB free in addition to the backup size.';
        }

        return $report;
    }

    public static function definition(ExtensionSettings $settings): ExtensionSettingsDefinition
    {
        $defaults = self::defaults();
        $limit = ['required', 'integer', 'min:1', 'max:9007199254740991'];

        return new ExtensionSettingsDefinition($settings, [
            Field::make('root', 'root', $defaults['root'], ['bail', 'required', 'string', 'max:1024',
                static function (string $attribute, mixed $path, Closure $fail): void {
                    $report = LocalArchiveStorage::inspectDirectory($path);
                    if ($report['errors']) {
                        $fail(implode(' ', $report['errors']));
                    }
                },
            ])->label('Archive directory')->help('Use a shared container path such as /archives, owned by the PHP user with mode 0700. Run Test storage in Server Archives to diagnose the saved path. Changing it does not move archives.'),
            Field::make('key', 'key', null, ['bail', 'required', 'string', 'size:44',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    $bytes = base64_decode($value, true);
                    if ($bytes === false || strlen($bytes) !== 32 || base64_encode($bytes) !== $value) {
                        $fail('Enter 32 random bytes encoded as standard Base64.');

                        return;
                    }
                    $current = self::values()['key'];
                    if ($current && ! hash_equals($current, $value) && Archive::query()->exists()) {
                        $fail('Existing archives require the original key. Changing this field cannot re-encrypt them.');
                    }
                },
            ])->secret()->label('Archive encryption key')->help('Back up this key independently. Use the original key for existing archives. Blank keeps the current key or environment fallback.'),
            Field::make('max_import', 'max_import', $defaults['max_import'], $limit)->field('number')
                ->label('Maximum import size in bytes')->help('Combined portable members. Browser uploads also have a 128 MiB cap.'),
            Field::make('max_expanded', 'max_expanded', $defaults['max_expanded'], $limit)->field('number')
                ->label('Maximum expanded size in bytes')->help('Applies separately to the server tar and each database dump.'),
            Field::make('allow_http', 'allow_http', false, ['required', 'boolean'])->field('toggle')
                ->label('Allow HTTP Wings nodes')->help('Only enable on an isolated trusted network. All Panel nodes configured for HTTP will transmit credentials and files without TLS. HTTPS nodes stay on HTTPS. Archive & Delete requires HTTPS.'),
            Field::make('allow_delete', 'allow_delete', $defaults['allow_delete'], ['required', 'boolean'])->field('toggle')
                ->label('Enable Archive & Delete')->help('Experimental. Allows administrators to permanently delete a server after verification. Leave off outside disposable testing.'),
            Field::make('require_archive', 'require_archive', $defaults['require_archive'], ['required', 'boolean'])->field('toggle')
                ->label('Block ordinary server deletion')->help('Blocks normal Panel deletion while the guard is active, except during installation. With Archive & Delete off, both paths are blocked.'),
        ]);
    }
}
