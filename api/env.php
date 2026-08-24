<?php
/* ============================================================================
   JivanSetu — .env reader

   A deliberately small one. Composer's vlucas/phpdotenv would do this too, but
   it is one more thing to install on a shared host, and this file is thirty
   lines of parsing that never changes.

   Why a .env at all, when config.php could hold the values? Because the two
   have different lifetimes. config.php is code: it is written once, committed,
   and uploaded. The database password and the Gmail App Password are not code —
   they differ between the laptop and the host, and they must never travel with
   the project. Splitting them out means the file you upload has no secrets in
   it, and the file with secrets is never uploaded twice.

   Missing .env is not an error. Every value falls back to the default passed to
   env(), so a machine that has never seen a .env still runs on config.php's
   built-in local defaults — which is what makes this safe to add to a working
   project without breaking it.
   ========================================================================== */

/**
 * Read the .env file once and return it as an array.
 *
 * Understands:  KEY=value        # comment
 *               KEY="value with spaces"
 *               KEY='raw $value'   (single quotes are not interpolated)
 * Ignores blank lines, comment lines, and anything without an "=".
 */
function env_all(): array
{
    static $vars = null;
    if ($vars !== null) return $vars;

    $vars = [];
    $file = dirname(__DIR__) . '/.env';
    if (!is_readable($file)) return $vars;

    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;

        [$key, $val] = explode('=', $line, 2);
        $key = trim($key);
        $val = trim($val);

        /* Quoted values keep everything inside the quotes, including the "#" of
           what would otherwise look like a trailing comment. An App Password has
           no "#" in it, but a database password very well might. */
        if (strlen($val) > 1 && ($val[0] === '"' || $val[0] === "'")
            && $val[-1] === $val[0]) {
            $val = substr($val, 1, -1);
        } elseif (str_contains($val, ' #')) {
            $val = rtrim(explode(' #', $val, 2)[0]);
        }

        $vars[$key] = $val;
    }

    return $vars;
}

/**
 * One value from .env, or $default when it is absent or blank.
 *
 * "true"/"false" come back as real booleans, because 'debug' and 'enabled' are
 * flags and a string "false" is truthy — the exact bug this coercion prevents.
 */
function env(string $key, mixed $default = null): mixed
{
    $vars = env_all();
    if (!array_key_exists($key, $vars) || $vars[$key] === '') return $default;

    $val = $vars[$key];
    return match (strtolower($val)) {
        'true'        => true,
        'false'       => false,
        'null', 'nil' => null,
        default       => $val,
    };
}
