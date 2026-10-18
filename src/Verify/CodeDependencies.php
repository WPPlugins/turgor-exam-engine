<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Does any OTHER code on this site call LearnDash directly?
 *
 * THE LAST CATEGORY, AND THE ONE THAT FAILS HARDEST
 *
 * Everything checked so far degrades quietly. A missing widget leaves a gap; a
 * missing shortcode prints its own name; a missing post type breaks a URL.
 * Unpleasant, survivable, and all of it now answered.
 *
 * A theme template calling `learndash_get_course_id()` does not degrade. It is
 * a call to an undefined function, which in PHP 8 is an Error, which in
 * WordPress is a white screen on every page that runs it. If that call sits in
 * header.php it is a white screen on the whole site.
 *
 * Nothing built so far would find it. The dependency report covers the SERVING
 * code in this plugin; the content survey covers what is written in pages. A
 * theme is neither - it is PHP that WordPress loads on every request, and on
 * this site it is where anything custom would have been put.
 *
 * WHAT IT READS
 *
 * The active theme and its parent, the must-use plugins, and every other
 * active plugin. Files, not the database - so it finds code that has never
 * run, which is the point: a call in a template used by one page is exactly
 * the one nobody remembers.
 *
 * GUARDED CALLS ARE REPORTED SEPARATELY, NOT IGNORED
 *
 * `if (function_exists('learndash_get_course_id'))` is a call that survives
 * LearnDash being removed - the branch simply stops running. That is a real
 * distinction and worth drawing, but it is NOT the same as safe: whatever the
 * branch was doing stops happening, and if it was drawing the course
 * navigation then the page still loses it. So guarded calls are counted and
 * listed apart rather than filtered out.
 *
 * READ-ONLY. Reads files; writes nothing.
 */
final class CodeDependencies
{
    /**
     * Skipped wholesale, because scanning them answers a question nobody
     * asked. `vendor` and `node_modules` are third-party trees, and a minified
     * asset is not code anybody is going to fix.
     */
    private const SKIP_DIRS = ['vendor', 'node_modules', '.git', 'tests', 'test'];

    /**
     * How many files to read per source before giving up on it.
     *
     * A theme is tens of files and a plugin rarely more than a few hundred.
     * This is here so a pathological tree cannot turn an admin page into a
     * timeout, and the report says when it has been hit rather than quietly
     * returning a short answer.
     */
    private const FILE_CAP = 1500;

    /**
     * @return array<string, mixed>
     */
    public static function run(int $perSourceLimit = 25): array
    {
        $sources = [];

        foreach (self::sources() as $source) {
            $found = self::scan($source['path'], $perSourceLimit);

            // A source with nothing in it is not worth a line in the report -
            // most of them will be clean and listing them all buries the ones
            // that are not.
            if ($found['unguarded'] === [] && $found['probably_guarded'] === [] && $found['guarded'] === []) {
                continue;
            }

            $sources[] = array_merge($source, $found);
        }

        // Split before counting. An add-on's unguarded calls are not a
        // blocker, because the add-on is deactivated in the same operation and
        // they never run again.
        $addons      = array_values(array_filter($sources, static fn (array $s): bool => $s['type'] === 'learndash add-on'));
        $independent = array_values(array_filter($sources, static fn (array $s): bool => $s['type'] !== 'learndash add-on'));

        $counter = static fn (string $key): callable =>
            static fn (int $carry, array $source): int => $carry + count($source[$key]);

        $unguarded = (int) array_reduce($independent, $counter('unguarded'), 0);
        $guarded   = (int) array_reduce($independent, $counter('guarded'), 0);
        $probable  = (int) array_reduce($independent, $counter('probably_guarded'), 0);

        return [
            'sources'         => $independent,
            'addons'          => $addons,
            'addon_calls'     => (int) array_reduce($addons, $counter('unguarded'), 0),
            'unguarded_total' => $unguarded,
            'guarded_total'   => $guarded,

            // Guarded somewhere in the same file but not on the path this
            // scan can see - almost always an early-return helper. Counted
            // apart from both certainties rather than being guessed into
            // one of them.
            'probable_total'  => $probable,

            // Only an unguarded call in something that OUTLIVES LearnDash is a
            // blocker. A guarded one changes behaviour without taking the site
            // down, which is a different conversation and a different urgency.
            'severity'        => $unguarded === 0 ? 'handled' : 'blocks',
        ];
    }

    /**
     * Does this plugin exist only to extend LearnDash?
     *
     * WHY THE REPORT IS WRONG WITHOUT THIS
     *
     * The first run found 347 unguarded calls and said each one was "a white
     * screen on every page that reaches it". True of a theme. Not true of
     * learndash-woocommerce, ld-dashboard or powerpack-for-learndash, which do
     * not survive LearnDash being removed because they have no reason to
     * exist without it. They are deactivated in the same operation, and their
     * internal calls never run again.
     *
     * Reported as blockers, they turn a short list of real problems into 347
     * of them - the same overstatement as counting an empty section as
     * breakage, and the surest way to make a report worth ignoring.
     *
     * DECLARED, NOT GUESSED. `Requires Plugins` is WordPress's own field for
     * exactly this and needs no interpretation. The name and description are
     * read as a fallback because most of these predate that header, and a
     * plugin calling itself "LearnDash WooCommerce Integration" has told you
     * what it is.
     *
     * A plugin that says nothing is left in the list, which is the safe
     * direction: an add-on wrongly classed as independent gets reviewed
     * unnecessarily, while an independent plugin wrongly classed as an add-on
     * would be dismissed without one.
     */
    private static function isLearnDashAddon(string $slug): bool
    {
        $file = self::pluginFileFor($slug);

        if ($file === null) {
            return false;
        }

        if (! function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $data = get_plugins()[$file] ?? [];

        // WordPress 6.5's own dependency declaration. Unambiguous when present.
        $requires = (string) ($data['RequiresPlugins'] ?? '');

        if ($requires !== '' && str_contains(strtolower($requires), 'learndash')) {
            return true;
        }

        $haystack = strtolower(
            ($data['Name'] ?? '') . ' ' . ($data['Description'] ?? '') . ' ' . $slug
        );

        return str_contains($haystack, 'learndash') || str_starts_with($slug, 'ld-');
    }

    private static function pluginFileFor(string $slug): ?string
    {
        foreach (self::activePlugins() as $file) {
            if (explode('/', $file)[0] === $slug) {
                return $file;
            }
        }

        return null;
    }

    /**
     * Everything WordPress loads as PHP on a normal request.
     *
     * @return array<int, array{name:string, type:string, path:string}>
     */
    private static function sources(): array
    {
        $sources = [];

        $theme = wp_get_theme();

        if ($theme->exists()) {
            $sources[] = [
                'name' => (string) $theme->get('Name'),
                'type' => 'theme',
                'path' => (string) $theme->get_stylesheet_directory(),
            ];

            $parent = $theme->parent();

            if ($parent !== false && $parent->exists()) {
                $sources[] = [
                    'name' => (string) $parent->get('Name'),
                    'type' => 'parent theme',
                    'path' => (string) $parent->get_template_directory(),
                ];
            }
        }

        // The folder WordPress loaded the must-use plugins from, found from
        // the files themselves rather than a path constant.
        $muPlugins = wp_get_mu_plugins();

        if ($muPlugins !== []) {
            $sources[] = ['name' => 'must-use plugins', 'type' => 'mu-plugins', 'path' => dirname($muPlugins[0])];
        }

        // Other active plugins. LearnDash itself is skipped for the obvious
        // reason, and so is this plugin - our own LearnDash calls are already
        // catalogued by LearnDashDependencies, with a consequence written
        // against each one.
        foreach (wp_get_active_and_valid_plugins() as $pluginFile) {
            $file = plugin_basename($pluginFile);

            // A single-file plugin (hello.php) has no folder of its own to scan.
            if (! str_contains($file, '/')) {
                continue;
            }

            $slug = explode('/', $file)[0];

            if ($slug === 'sfwd-lms' || $slug === basename(dirname(__DIR__, 2))) {
                continue;
            }

            $path = untrailingslashit(plugin_dir_path($pluginFile));

            if (is_dir($path)) {
                $sources[] = [
                    'name' => $slug,
                    'type' => self::isLearnDashAddon($slug) ? 'learndash add-on' : 'plugin',
                    'path' => $path,
                ];
            }
        }

        return $sources;
    }

    /**
     * @return string[]
     */
    private static function activePlugins(): array
    {
        $active = get_option('active_plugins', []);

        return is_array($active) ? array_map('strval', $active) : [];
    }

    /**
     * @return array{files:int, capped:bool,
     *   unguarded:array<int, array{file:string, line:int, symbol:string}>,
     *   guarded:array<int, array{file:string, line:int, symbol:string}>}
     */
    private static function scan(string $path, int $limit): array
    {
        $result = [
            'files'            => 0,
            'capped'           => false,
            'unguarded'        => [],
            'probably_guarded' => [],
            'guarded'          => [],
        ];

        if (! is_dir($path)) {
            return $result;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                static fn ($current): bool => ! $current->isDir()
                    || ! in_array($current->getFilename(), self::SKIP_DIRS, true)
            )
        );

        foreach ($iterator as $file) {
            if (! $file->isFile() || strtolower($file->getExtension()) !== 'php') {
                continue;
            }

            if ($result['files'] >= self::FILE_CAP) {
                $result['capped'] = true;
                break;
            }

            $result['files']++;

            $filePath = (string) $file->getPathname();

            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- scanning local plugin files, not a remote URL.
            $contents = is_readable($filePath) ? file_get_contents($filePath) : false;

            if ($contents === false || ! preg_match('/learndash|sfwd|LD_/i', $contents)) {
                continue;
            }

            self::inspect($contents, self::relative($path, (string) $file->getPathname()), $result, $limit);
        }

        return $result;
    }

    /**
     * @param array{files:int, capped:bool, unguarded:array<int, mixed>, guarded:array<int, mixed>} $result
     */
    private static function inspect(string $contents, string $file, array &$result, int $limit): void
    {
        $lines = explode("\n", $contents);

        foreach ($lines as $index => $line) {
            // Function calls and class references that only LearnDash defines.
            // `sfwd-` post type STRINGS are excluded deliberately: those are
            // data, they survive LearnDash perfectly well, and counting them
            // would bury the calls that actually fatal.
            if (! preg_match_all(
                '/\b(learndash_\w+|sfwd_lms_\w+|SFWD_LMS|LD_[A-Z]\w*)\s*(?=\(|::)/',
                $line,
                $matches
            )) {
                continue;
            }

            foreach ($matches[1] as $symbol) {
                $entry = [
                    'file'   => $file,
                    'line'   => $index + 1,
                    'symbol' => (string) $symbol,
                ];

                $bucket = self::guardState($lines, $index, (string) $symbol);

                if (count($result[$bucket]) < $limit) {
                    $result[$bucket][] = $entry;
                }
            }
        }
    }

    /**
     * How well protected is this call?
     *
     * WHY A SIX-LINE WINDOW WAS NOT ENOUGH, PROVEN ON REAL CODE
     *
     * The first version looked back six lines for a guard naming the same
     * symbol, and called anything else a white screen. Run against this
     * site's own lb-app-api plugin it reported four FATAL RISKS. All four
     * were wrong, and both blind spots showed up in one report:
     *
     *   1. A guard at the TOP OF THE FUNCTION, more than six lines up:
     *
     *        function turgee_check_quiz_access( $quiz_post_id, $user_id ) {
     *            if ( ! function_exists( 'sfwd_lms_has_access' ) ) {
     *                return new WP_Error( ... );
     *            }
     *            ...eight lines...
     *            if ( ! sfwd_lms_has_access( $course_id, $user_id ) ) {  // "FATAL"
     *
     *      The same call two lines higher was correctly reported as guarded.
     *      The window, not the code, decided which.
     *
     *   2. A guard in a DIFFERENT FUNCTION, reached by an early return:
     *      turgee_submit_quiz() calls turgee_check_quiz_access() first and returns
     *      its WP_Error, so the calls below it are unreachable without
     *      LearnDash. No amount of looking upward in the file finds that.
     *
     * The first is fixed here by searching back to the enclosing function
     * instead of a fixed number of lines. The second cannot be answered
     * without following control flow, so it gets its own honest label
     * rather than being asserted either way.
     *
     * BEING WRONG IN THE ALARMING DIRECTION IS NOT FREE
     *
     * The old docblock said listing a call in the more alarming column was
     * "the safe direction to be wrong in". That was too comfortable. A
     * report claiming 58 white screens in code that has none is a report
     * that gets ignored, or worse, acted on - somebody adds guards to
     * already-guarded code and concludes the tool is noise. It is the same
     * mistake as counting add-ons as blockers, which this file already
     * exists to have fixed once.
     *
     * @param string[] $lines
     * @return string 'guarded' | 'probably_guarded' | 'unguarded'
     */
    private static function guardState(array $lines, int $index, string $symbol): string
    {
        // Directly guarded: a check naming this symbol between the top of
        // the enclosing function and the call itself.
        for ($i = self::functionStart($lines, $index); $i <= $index; $i++) {
            if (self::isGuardLine($lines[$i], $symbol)) {
                return 'guarded';
            }
        }

        // Guarded SOMEWHERE in this file, but not on the path we can see.
        // Usually the early-return helper above: a file that knows to check
        // this symbol is very unlikely to have one unprotected call to it,
        // and saying so is more useful than either silence or an alarm.
        foreach ($lines as $line) {
            if (self::isGuardLine($line, $symbol)) {
                return 'probably_guarded';
            }
        }

        return 'unguarded';
    }

    private static function isGuardLine(string $line, string $symbol): bool
    {
        return preg_match(
            '/(function_exists|class_exists|method_exists|is_plugin_active|did_action)\s*\(/',
            $line
        ) === 1 && str_contains($line, $symbol);
    }

    /**
     * The line the enclosing function opens on.
     *
     * Capped, because a file with no function declaration above the call -
     * top-level procedural code - would otherwise scan to line 0 and treat
     * an unrelated guard hundreds of lines up as protection.
     *
     * @param string[] $lines
     */
    private static function functionStart(array $lines, int $index): int
    {
        $floor = max(0, $index - 400);

        for ($i = $index; $i >= $floor; $i--) {
            if (preg_match('/^\s*(?:(?:public|private|protected|static|final|abstract)\s+)*function\s/', $lines[$i]) === 1) {
                return $i;
            }
        }

        return $floor;
    }

    private static function relative(string $root, string $file): string
    {
        $normalisedRoot = rtrim(str_replace('\\', '/', $root), '/') . '/';
        $normalisedFile = str_replace('\\', '/', $file);

        return str_starts_with($normalisedFile, $normalisedRoot)
            ? substr($normalisedFile, strlen($normalisedRoot))
            : $normalisedFile;
    }
}
