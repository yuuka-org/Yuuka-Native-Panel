<?php
declare(strict_types=1);

/**
 * Centralized input validators. Every value that eventually reaches
 * Executor::run() (and therefore panel-exec.sh / PM2 / Nginx / MySQL) MUST
 * pass through here first. Validation here is defense-in-depth alongside
 * the identical regexes enforced again inside panel-exec.sh itself.
 */
final class Validator
{
    public static function domain(string $value): bool
    {
        return (bool) preg_match(
            '/^[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(\.[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)+$/D',
            $value
        ) && strlen($value) <= 190;
    }

    public static function email(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function appName(string $value): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_-]{0,63}$/D', $value);
    }

    public static function dbName(string $value): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $value);
    }

    public static function dbUser(string $value): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9_]{1,32}$/D', $value);
    }

    public static function username(string $value): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9_.-]{3,64}$/D', $value);
    }

    public static function port(int $value, int $min = 1024, int $max = 65535): bool
    {
        return $value >= $min && $value <= $max;
    }

    public static function phpVersion(string $value, array $allowed): bool
    {
        return in_array($value, $allowed, true);
    }

    public static function nodeVersion(string $value, array $allowed): bool
    {
        return in_array($value, $allowed, true);
    }

    public static function absolutePathWithin(string $path, string $base): bool
    {
        $real = realpath($path) ?: $path;
        $realBase = realpath($base) ?: $base;
        return str_starts_with($real, rtrim($realBase, '/') . '/') || $real === $realBase;
    }

    /** Environment variable names: uppercase, digits, underscore - shell/PM2 safe */
    public static function envVarName(string $value): bool
    {
        return (bool) preg_match('/^[A-Z_][A-Z0-9_]{0,127}$/D', $value);
    }

    public static function envVarValue(string $value): bool
    {
        // Disallow raw newlines/NUL which could break the ecosystem.config.cjs
        // serialization; the value itself is always emitted as a JSON string,
        // never interpolated into a shell command.
        return !str_contains($value, "\0") && strlen($value) <= 8192;
    }

    public static function cronSchedule(string $value): bool
    {
        // Standard 5-field cron expression (minute hour day month weekday),
        // permissive charset but no shell metacharacters whatsoever.
        $fields = preg_split('/\s+/', trim($value));
        if ($fields === false || count($fields) !== 5) {
            return false;
        }
        foreach ($fields as $field) {
            if (!preg_match('/^[0-9*\/,-]{1,32}$/D', $field)) {
                return false;
            }
        }
        return true;
    }

    public static function relativeScriptPath(string $value): bool
    {
        if (str_contains($value, '..') || str_starts_with($value, '/')) {
            return false;
        }
        return (bool) preg_match('#^[a-zA-Z0-9_./-]{1,255}$#D', $value);
    }

    /**
     * Node.js app build command (e.g. "npm run build") - deliberately no
     * shell metacharacters (;&|`$(){}<>) at all, since panel-exec.sh's
     * as_nodeapps() interpolates this straight into a `bash -lc "..."`
     * string rather than passing it as a discrete argv element. Mirrors
     * RE_BUILD_COMMAND in panel-exec.sh exactly.
     */
    /**
     * Python start command: arguments for the app's .venv/bin/python, e.g.
     * "app.py", "-m uvicorn main:app --port $PORT". Passed to PM2 as args,
     * never through a shell - still no quotes/metacharacters, and no "..".
     */
    public static function pythonStartCommand(string $value): bool
    {
        // No absolute paths (a word starting with "/" - also after "=" or
        // ":" as in --directory=/ or unix:/x) and no "..": the app may only
        // run/serve what is inside its own folder.
        return strlen($value) <= 255 && !str_contains($value, '..')
            && (bool) preg_match('#^[A-Za-z0-9_./:=,@+$-]+( [A-Za-z0-9_./:=,@+$-]+)*$#D', $value)
            && !preg_match('#(^|[ =:])/#', $value);
    }

    /**
     * Go app: "<binary> [args]" - the binary is a path relative to the app
     * folder (built by `go build -o <binary>`), arguments as for Python.
     */
    public static function goStartCommand(string $value): bool
    {
        $bin = explode(' ', $value, 2)[0];
        return self::pythonStartCommand($value)
            && (bool) preg_match('#^(\./)?[A-Za-z0-9_][A-Za-z0-9_./-]*$#D', $bin) && !str_ends_with($bin, '/')
            // the binary is `go build -o` output - never a source/module file
            && !preg_match('#(\.go|(^|/)go\.(mod|sum))$#D', $bin);
    }

    /** Bun app: arguments for `bun` (index.ts, run start, --hot src/index.ts). */
    public static function bunStartCommand(string $value): bool
    {
        return self::pythonStartCommand($value);
    }

    public static function buildCommand(string $value): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9_.\/ -]{1,255}$/D', $value);
    }

    /**
     * HTTPS-only git remote URL (no git@host:path SSH form - that would
     * need a deploy key provisioned for www-data, a whole separate
     * credential-management surface not built here). A private repo is
     * still reachable by embedding a token in the URL itself
     * (https://user:TOKEN@host/...), which git supports natively. Mirrors
     * RE_GIT_URL in panel-exec.sh exactly.
     */
    public static function gitUrl(string $value): bool
    {
        // Bound kept in sync with RE_GIT_URL in panel-exec.sh (200, not
        // 500) - see that constant's comment for why.
        return (bool) preg_match('/^https:\/\/[a-zA-Z0-9._~:\/?#@!$&*+,;=%-]{1,200}$/D', $value);
    }

    /** Mirrors RE_GIT_BRANCH in panel-exec.sh exactly. */
    public static function gitBranch(string $value): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9._\/-]{1,200}$/D', $value);
    }

    public static function maxMemoryRestart(string $value): bool
    {
        return (bool) preg_match('/^[0-9]{1,6}[KMG]?$/D', $value);
    }

    /**
     * A relative path INSIDE a File Manager scope (website document root or
     * node app project dir). Unlike relativeScriptPath(), this allows
     * spaces/unicode/most punctuation in real-world filenames - the actual
     * escape-prevention guarantee comes from realpath containment
     * (absolutePathWithin()) applied to the resolved path both here and
     * again inside panel-exec.sh, not from a strict charset whitelist.
     * Empty string is valid and means "scope root".
     */
    public static function relativeFilePath(string $value): bool
    {
        if ($value === '') {
            return true;
        }
        if (str_contains($value, "\0") || str_contains($value, '..') || str_starts_with($value, '/')) {
            return false;
        }
        return strlen($value) <= 4096;
    }

    /**
     * A single path segment (filename/foldername only, no directory
     * separators) - used for "new folder name" and rename targets, which
     * are intentionally restricted to same-directory renames in v1.
     */
    public static function fileBaseName(string $value): bool
    {
        if ($value === '' || $value === '.' || $value === '..') {
            return false;
        }
        if (str_contains($value, "\0") || str_contains($value, '/')) {
            return false;
        }
        return strlen($value) <= 255;
    }

    /** website | nodeapp - the two File Manager scopes */
    public static function fileManagerScope(string $value): bool
    {
        // "www" / "nodeapps" are Explorer-style root-browse scopes covering
        // the entire document-root / node-app base directory at once, not
        // scoped to one specific website/app - see FileManagerService.
        return in_array($value, ['website', 'nodeapp', 'www', 'nodeapps'], true);
    }

    /** website|nodeapp scoped to one specific site/app, or www|nodeapps to browse everything. */
    public static function fileManagerRootScope(string $value): bool
    {
        return in_array($value, ['www', 'nodeapps'], true);
    }

    public static function sitename(string $value): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9._-]{0,199}$/D', $value);
    }

    public static function serviceName(string $value): bool
    {
        static $whitelist = [
            'nginx', 'mariadb', 'cloudflared',
            'php7.4-fpm', 'php8.0-fpm', 'php8.1-fpm', 'php8.2-fpm', 'php8.3-fpm', 'php8.4-fpm',
        ];
        return in_array($value, $whitelist, true);
    }

    /**
     * A WordPress.org plugin/theme directory slug - lowercase letters,
     * digits and single hyphens between words (matches WordPress.org's own
     * slug policy). Used before that slug is ever interpolated into
     * https://api.wordpress.org/{plugins|themes}/info/1.0/{slug}.json, so
     * this is the SSRF closure for that path, same role dbName() etc. play
     * elsewhere in this file.
     */
    public static function wpSlug(string $value): bool
    {
        return strlen($value) <= 200 && (bool) preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/D', $value);
    }

    /**
     * File Manager chmod mode - exactly 3 octal digits (structurally
     * rejects a 4th digit, i.e. setuid/setgid/sticky, not just "not
     * offered in the UI"), and the last digit (other/world) may not have
     * the write bit set. Mirrors panel-exec.sh's op_files_chmod exactly -
     * validated at both layers like every other rule in this file.
     */
    public static function chmodMode(string $value): bool
    {
        if (!preg_match('/^[0-7]{3}$/D', $value)) {
            return false;
        }
        return !in_array($value[2], ['2', '3', '6', '7'], true);
    }

    public static function healthCheckUrl(string $value): bool
    {
        $parts = parse_url($value);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }
        return in_array($parts['scheme'], ['http', 'https'], true);
    }

    /**
     * A Website PHP/Static document root - must live under /var/www/,
     * never outside it. Deliberately NOT tied to one specific domain's own
     * folder: an admin may legitimately point a domain's root at another
     * site's existing folder/subfolder (shared content, monorepo-style
     * multi-domain setups), and renaming "Domain" in Settings should not
     * force Document Root to change in lockstep. Charset is restricted
     * (not just the /var/www/ + no ".." checks) because this value is
     * interpolated directly into Nginx's `root` directive - unlike the
     * previous behavior (always auto-derived as "/var/www/<domain>/public",
     * never user-supplied), it's now free text from a form, so a stray
     * `;`/newline/quote here could inject extra directives the exact same
     * way an unvalidated Reverse Proxy target URL could (see targetUrl()).
     */
    public static function documentRoot(string $value): bool
    {
        if (!str_starts_with($value, '/var/www/') || str_contains($value, '..') || strlen($value) > 255) {
            return false;
        }
        return (bool) preg_match('#^[a-zA-Z0-9._/-]+$#D', $value);
    }

    /** Space-separated list of index filenames (nginx `index` directive value). */
    public static function indexFileList(string $value): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9_.-]{1,64}( [a-zA-Z0-9_.-]{1,64}){0,9}$/D', $value);
    }

    /**
     * Redirect/Reverse-Proxy target - full http(s) URL. Interpolated
     * directly into an Nginx directive (`proxy_pass`/`return 301`), so
     * this is NOT just "is it a URL" (parse_url() alone happily accepts
     * spaces/quotes/semicolons/newlines in the path/query, any of which
     * could break out of the directive and inject arbitrary extra Nginx
     * config) - the charset itself is restricted to what a URL actually
     * needs, same approach as gitUrl() above.
     */
    public static function targetUrl(string $value): bool
    {
        if (strlen($value) > 255 || !preg_match('/^https?:\/\/[a-zA-Z0-9._~:\/?#\[\]@!$&*+,=%-]{1,240}$/D', $value)) {
            return false;
        }
        $parts = parse_url($value);
        return $parts !== false && isset($parts['scheme'], $parts['host']) && in_array($parts['scheme'], ['http', 'https'], true);
    }

    /** Reverse Proxy path prefix - an absolute Nginx location path. */
    public static function urlPathPrefix(string $value): bool
    {
        return (bool) preg_match('#^/[a-zA-Z0-9_./-]{0,254}$#D', $value);
    }

    /** Comma-separated file extensions - Hotlink Protection's URL Suffix and Deny Access's Suffix, both backed by the same tag-chip UI. */
    public static function extensionCsvList(string $value): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9]{1,10}(,[a-zA-Z0-9]{1,10}){0,29}$/D', $value);
    }

    /** One allowed referrer per line - domains, optionally with a leading "*." wildcard. */
    public static function referrerList(string $value): bool
    {
        if (strlen($value) > 4096) {
            return false;
        }
        foreach (preg_split('/\r\n|\r|\n/', trim($value)) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $bare = str_starts_with($line, '*.') ? substr($line, 2) : $line;
            if (!self::domain($bare)) {
                return false;
            }
        }
        return true;
    }

    /** Plugin directory/slug name - mirrors panel-exec.sh's RE_PLUGIN_SLUG exactly. */
    public static function pluginSlug(string $value): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $value);
    }

    /** Plugin bin/*.sh script name (without extension) - mirrors panel-exec.sh's RE_PLUGIN_SCRIPT exactly. */
    public static function pluginScript(string $value): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $value);
    }

    /**
     * Settings > General's Security Entrance path - mirrors
     * panel-exec.sh's RE_SECURITY_ENTRANCE_PATH exactly (validated at
     * both layers, same as every other privileged operation in this
     * codebase). Deliberately narrow (alnum/dash/underscore only) since
     * this becomes a literal Nginx `location =` path segment.
     */
    public static function securityEntrancePath(string $value): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9_-]{3,64}$/D', $value);
    }
}
