<?php

namespace Treconyl\ApexFinder;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/** Authorization entry points: an app-supplied closure, a Gate ability, and the per-folder rules from config. */
final class ApexFinder
{
    public const ACTIONS = ['view', 'upload', 'create_folder', 'rename', 'move', 'copy', 'delete', 'edit'];

    private static ?Closure $callback = null;

    /** fn (Request $request, string $action, string $folder): bool. Register in a service provider's boot(). */
    public static function authorizeUsing(?Closure $callback): void
    {
        self::$callback = $callback;
    }

    /** Whether $action is allowed in $folder (path relative to the library root). */
    public static function allows(Request $request, string $action, string $folder): bool
    {
        if (in_array($action, self::rule($folder)['deny'] ?? [], true)) {
            return false;
        }
        if (self::$callback !== null) {
            return (bool) (self::$callback)($request, $action, $folder);
        }
        $gate = config('apexfinder.gate');

        return ! is_string($gate) || $gate === '' || Gate::allows($gate, [$action, $folder]);
    }

    public static function authorize(Request $request, string $action, string $folder): void
    {
        abort_unless(self::allows($request, $action, $folder), 403, self::t('forbidden'));
    }

    /** First rule whose pattern matches the folder; the root folder is ''. */
    public static function rule(string $folder): array
    {
        foreach ((array) config('apexfinder.rules', []) as $pattern => $rule) {
            if (Str::is((string) $pattern, $folder)) {
                return (array) $rule;
            }
        }

        return [];
    }

    /** Actions allowed in a folder, for the UI to hide buttons (the server still checks every request). */
    public static function permissions(Request $request, string $folder): array
    {
        $out = [];
        foreach (self::ACTIONS as $action) {
            $out[$action] = self::allows($request, $action, $folder);
        }

        return $out;
    }

    /** Route names without the configured prefix, e.g. for a permission map: array_map(fn ($n) => "apexfinder.$n", ApexFinder::routeNames()). */
    public static function routeNames(): array
    {
        return ['page', 'list', 'folders', 'info', 'thumb', 'folder', 'upload', 'chunk', 'quick-upload', 'rename', 'move', 'copy', 'delete', 'edit'];
    }

    public static function t(string $key, array $replace = []): string
    {
        return __('apexfinder::messages.'.$key, $replace, self::locale());
    }

    public static function locale(): string
    {
        return config('apexfinder.locale') === 'en' ? 'en' : 'vi';
    }
}
