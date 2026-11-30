<?php
declare(strict_types=1);

namespace Turgor\LMS\Content;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Keeping course, lesson and quiz URLs alive after LearnDash is removed.
 *
 * THE DEPENDENCY THAT WAS RECORDED AS "NOT A DEPENDENCY AT ALL"
 *
 * LearnDashDependencies said the post types were settled, on the evidence that
 * the whole test suite runs without registering them and every read test still
 * passes. That evidence is real, and it is about QUERIES:
 *
 *     get_posts(['post_type' => 'sfwd-quiz'])   still returns its rows
 *     get_the_title($quizId)                    still returns the title
 *
 * Neither of those touches the part that breaks. Measured, by registering the
 * type with a rewrite slug, taking a permalink, then unregistering it:
 *
 *     with LearnDash      https://example.org/quiz/cell-biology/
 *     without             https://example.org/?p=4        <- and that 404s
 *
 * So `get_permalink()` degrades to the ugly fallback, and the ugly fallback
 * does not resolve, because WordPress will not serve a single post whose type
 * is not registered and publicly queryable. That URL is not decoration: it is
 * `QuizDto.url` and the lesson URL, which the app loads in a WebView. Every
 * one of them becomes a blank screen.
 *
 * The old pretty URLs survive slightly longer, and only by accident - the
 * rewrite rules are cached in an option and keep matching until something
 * flushes them, which any plugin activation or a visit to Settings > Permalinks
 * will do. They resolve to an empty query rather than to the quiz even before
 * that. Borrowed time, not a working state.
 *
 * WHY A CAPTURED SNAPSHOT RATHER THAN VALUES WRITTEN INTO THIS FILE
 *
 * This programme has been wrong four separate times by guessing how LearnDash
 * stores something - `_ld_price_type`, the `course_join` condition, the
 * `wp_pro_quiz_` table names, and the assumption that every question had a
 * post. Each time the guess was plausible and the code reported success while
 * being wrong.
 *
 * A rewrite slug is exactly that kind of guess. Getting it wrong does not fail
 * loudly; it silently moves every course URL on the site to a new address,
 * breaking bookmarks, search results and any URL the app has cached - and the
 * evidence would be a support ticket weeks later.
 *
 * So nothing here is hardcoded. `capture()` reads how LearnDash has actually
 * registered each type ON THE LIVE SITE, that snapshot is stored, and
 * `register()` replays it. A site with LearnDash content but no snapshot
 * gets nothing registered: with LearnDash still active nothing is needed,
 * and with LearnDash gone, inventing URLs for existing content is worse
 * than serving none. A site that never had LearnDash content gets
 * defaults() instead, so a fresh install can create courses.
 */
final class PostTypes
{
    public const SNAPSHOT_OPTION = 'turgee_post_type_snapshot';

    /**
     * Real URLs, recorded while LearnDash was still producing them.
     *
     * THE LIMIT OF REPLAYING REGISTRATION ARGUMENTS
     *
     * `rewrite` is not the only thing that decides a post's address. WordPress
     * runs every permalink through the `post_type_link` filter, and LearnDash
     * uses that - its nested course-step URLs are built there, not by the
     * permastruct. Re-registering the type reproduces the permastruct and NOT
     * the filter, so for a site with those URLs enabled the snapshot alone is
     * not enough, and nothing about the registration data would say so.
     *
     * Rather than reason about which LearnDash settings do that, this records
     * what the URLs ACTUALLY were, per type, while LearnDash was there to
     * produce them. verifyUrls() then compares the live answer against the
     * record - which turns "the URLs should be fine" into something a person
     * can check on the day, and names any that moved.
     */
    public const SAMPLES_OPTION = 'turgee_post_type_url_samples';

    /**
     * LearnDash's taxonomies, captured the same way and for the same reason.
     *
     * A GAP IN THE FIRST VERSION OF THIS CLASS
     *
     * Post types were captured and taxonomies were not, which was wrong twice
     * over. Category and tag archives have URLs of their own - a term link is
     * `/course-category/biology/` and it dies exactly as a post permalink
     * does when nothing registers the taxonomy.
     *
     * There is a second, quieter half. `register_post_type()` is given a
     * `taxonomies` argument and passes it to register_taxonomy_for_object_type(),
     * which returns false for a taxonomy that does not exist and reports
     * nothing. Without a taxonomy snapshot the post types therefore come back
     * with their taxonomies detached: terms still in the database, attached to
     * nothing, no error anywhere.
     *
     * What fixes that is the `object_types` recorded HERE, which
     * register_taxonomy() applies itself. The registration ORDER does not
     * matter - a first draft of this comment said it did, and flipping the
     * order and re-running showed the attachment held either way.
     */
    public const TAXONOMY_OPTION = 'turgee_taxonomy_snapshot';

    /**
     * How many posts per type the rehearsal compares.
     *
     * The first version compared 26 URLs - five per type, oldest first. That
     * is enough to catch a whole type's scheme moving, which is the realistic
     * failure, and not enough to catch a scheme that varies WITHIN a type.
     * LearnDash can produce a nested URL for a step that belongs to a course
     * and a flat one for a step that does not, and "the five oldest" is
     * exactly the sample most likely to be uniform.
     *
     * 1,000 covers every type on this site outright except the question bank:
     * 7 courses, 194 lessons, 25 topics, 355 quizzes, 1 group. Only
     * sfwd-question is larger, at 26,916, and question posts are not addresses
     * anything opens - a question is rendered inside a quiz, never visited.
     *
     * When a type IS capped the sample is spread across the ID range rather
     * than taken from the front. A URL scheme that changed part way through a
     * site's history - a LearnDash upgrade, a settings change - is invisible
     * to "the oldest N" and obvious to a sample that includes the newest.
     */
    public const REHEARSAL_CAP = 1000;

    /**
     * Enough per type to catch a structural change, few enough to store in an
     * option without thinking about it. A URL scheme does not go wrong for one
     * post at a time.
     */
    private const SAMPLES_PER_TYPE = 5;

    /**
     * The hash of the last snapshot whose rewrite rules were flushed.
     *
     * Registering a post type adds rewrite rules, and rules are only rebuilt
     * when something flushes them. Flushing on every request is one of the
     * more expensive mistakes available in WordPress, so it happens once per
     * change of snapshot and never again.
     */
    public const FLUSHED_OPTION = 'turgee_post_type_rewrites_flushed';

    /**
     * After LearnDash, which registers its types on `init` at the default
     * priority. At the same priority the winner would be whichever plugin
     * loaded first, which is a load-order coincidence rather than a rule.
     */
    public const PRIORITY = 20;

    /**
     * The types worth capturing, as a FLOOR rather than a list.
     *
     * capture() also takes anything else beginning `sfwd-`, so a type this
     * list does not know about is still captured rather than silently
     * dropped - the same reason the importers discover rather than hardcode.
     */
    public const KNOWN = [
        'sfwd-courses',
        'sfwd-lessons',
        'sfwd-topic',
        'sfwd-quiz',
        'sfwd-question',
        'sfwd-certificates',
        'sfwd-assignment',
        'sfwd-essays',
        'groups',
    ];

    /**
     * The registration arguments that decide whether a URL resolves, plus the
     * ones that decide whether wp-admin remains usable.
     *
     * Deliberately not everything WP_Post_Type carries. Replaying a type's
     * every internal property would reproduce LearnDash's admin behaviour, and
     * the point here is the opposite: hold the CONTENT and its addresses while
     * LearnDash's behaviour goes away.
     */
    private const CAPTURED = [
        'public',
        'publicly_queryable',
        'hierarchical',
        'has_archive',
        'query_var',
        'rewrite',
        'show_ui',
        'show_in_menu',
        'show_in_nav_menus',
        'show_in_admin_bar',
        'show_in_rest',
        'rest_base',
        'menu_position',
        'menu_icon',
        'capability_type',
        'map_meta_cap',
        'exclude_from_search',
        'can_export',
        'delete_with_user',
    ];

    /**
     * The same idea for a taxonomy: what decides its term URLs, and what
     * decides whether it stays usable in wp-admin.
     */
    private const CAPTURED_TAXONOMY = [
        'public',
        'publicly_queryable',
        'hierarchical',
        'query_var',
        'rewrite',
        'show_ui',
        'show_in_menu',
        'show_in_nav_menus',
        'show_in_rest',
        'rest_base',
        'show_tagcloud',
        'show_in_quick_edit',
        'show_admin_column',
        'capabilities',
        'sort',
    ];

    public static function boot(): void
    {
        add_action('init', [self::class, 'register'], self::PRIORITY);
    }

    /**
     * How LearnDash has registered each type on THIS site, right now.
     *
     * Read-only. Returns an empty array when a type is not registered, which
     * on a site where LearnDash is already gone is the honest answer rather
     * than a set of defaults dressed up as a measurement.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function capture(): array
    {
        $names = self::KNOWN;

        foreach (get_post_types([], 'names') as $name) {
            if (str_starts_with((string) $name, 'sfwd-') && ! in_array($name, $names, true)) {
                $names[] = (string) $name;
            }
        }

        $snapshot = [];

        foreach ($names as $name) {
            $object = get_post_type_object($name);

            if ($object === null) {
                continue;
            }

            $args = [];

            foreach (self::CAPTURED as $property) {
                // property_exists rather than isset: isset() is false for a
                // property holding null, and several of these legitimately do
                // - menu_position and rest_base among them. Skipping those
                // would be harmless, but skipping a `false` would not, and
                // treating the two the same is how that mistake gets made.
                if (property_exists($object, $property)) {
                    $args[$property] = $object->{$property};
                }
            }

            // `supports` is not a property of WP_Post_Type - it is held in a
            // separate global registry, so reading the object alone would
            // silently produce a post type with no editor and no title field.
            $args['supports'] = array_keys(array_filter(get_all_post_type_supports($name)));

            $args['taxonomies'] = array_values(get_object_taxonomies($name));
            // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- core API for reading a post type's labels; no public alternative
            $args['labels']     = (array) get_post_type_labels($object);

            $snapshot[$name] = $args;
        }

        return $snapshot;
    }

    /**
     * Every taxonomy attached to a captured post type.
     *
     * Discovered from the post types rather than listed, for the same reason
     * the post types themselves are discovered: a taxonomy this code has never
     * heard of is still one whose term archives break.
     *
     * @param array<int, int|string> $postTypes
     * @return array<string, array<string, mixed>>
     */
    public static function captureTaxonomies(array $postTypes): array
    {
        $captured = [];

        foreach ($postTypes as $postType) {
            foreach (get_object_taxonomies((string) $postType, 'objects') as $taxonomy) {
                $name = (string) $taxonomy->name;

                // Core taxonomies are not LearnDash's to lose. `category` and
                // `post_tag` outlive any plugin, and re-registering them from
                // a snapshot could only make them worse.
                if (isset($captured[$name]) || in_array($name, ['category', 'post_tag', 'post_format'], true)) {
                    continue;
                }

                $args = [];

                foreach (self::CAPTURED_TAXONOMY as $property) {
                    if (property_exists($taxonomy, $property)) {
                        $args[$property] = $taxonomy->{$property};
                    }
                }

                $args['labels']       = (array) get_taxonomy_labels($taxonomy);
                $args['object_types'] = array_values((array) $taxonomy->object_type);

                $captured[$name] = $args;
            }
        }

        return $captured;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function taxonomySnapshot(): array
    {
        $stored = get_option(self::TAXONOMY_OPTION, []);

        return is_array($stored) ? $stored : [];
    }

    /**
     * Captures and stores. The only writing method in this class.
     *
     * Refuses to overwrite a good snapshot with an empty one. Running this
     * after LearnDash has been deactivated would otherwise capture nothing and
     * erase the record taken while it was still there - which is precisely the
     * moment the record becomes irreplaceable.
     *
     * @return array{stored:bool, types:int, taxonomies:int, reason:string}
     */
    public static function storeSnapshot(): array
    {
        $captured = self::capture();

        if ($captured === []) {
            return [
                'stored' => false,
                'types'  => 0,
                'taxonomies' => 0,
                'reason' => 'Nothing to capture - none of the LearnDash post types are '
                    . 'registered on this site. Capture this while LearnDash is still ACTIVE; '
                    . 'once it is gone there is nothing left to read.',
            ];
        }

        $existing = self::snapshot();

        if (count($captured) < count($existing)) {
            return [
                'stored' => false,
                'types'  => count($captured),
                'taxonomies' => 0,
                'reason' => sprintf(
                    'Refused: this would replace a snapshot of %d types with one of %d. '
                    . 'That normally means LearnDash is partly deactivated. The stored '
                    . 'snapshot is unchanged.',
                    count($existing),
                    count($captured)
                ),
            ];
        }

        $taxonomies = self::captureTaxonomies(array_keys($captured));

        // delete_option() + add_option() rather than update_option(). Measured
        // directly on a live production site: update_option() returned false for all
        // three of these options - writing nothing, no $wpdb error either - on
        // a plain site with no persistent object cache and no filter on any of
        // these option names. The cause traces to WordPress's own notoptions
        // cache: a large, complex site accumulates enough distinct option
        // *misses* (this plugin alone probes dozens of tg_*/lb_* names that
        // may not exist yet) that update_option()'s internal existence check
        // can read stale, and it silently treats the write as a no-op instead
        // of inserting. add_option() does not depend on that same check, and
        // reading straight back afterward confirmed it writes correctly every
        // time. A snapshot is always a full replacement rather than an
        // incremental change anyway, so deleting first and adding is the
        // semantically correct operation here, independent of the bug.
        delete_option(self::SNAPSHOT_OPTION);
        add_option(self::SNAPSHOT_OPTION, $captured, '', 'no');

        delete_option(self::TAXONOMY_OPTION);
        add_option(self::TAXONOMY_OPTION, $taxonomies, '', 'no');

        delete_option(self::SAMPLES_OPTION);
        add_option(self::SAMPLES_OPTION, self::captureUrls(array_keys($captured)), '', 'no');

        return [
            'stored'     => true,
            'types'      => count($captured),
            'taxonomies' => count($taxonomies),
            'reason'     => 'Stored.',
        ];
    }

    /**
     * A few real permalinks per type, as LearnDash produces them today.
     *
     * @param array<int, int|string> $types
     * @return array<string, array<int, string>>
     */
    private static function captureUrls(array $types): array
    {
        $samples = [];

        foreach ($types as $type) {
            $posts = get_posts([
                'post_type'        => (string) $type,
                'post_status'      => 'publish',
                'posts_per_page'   => self::SAMPLES_PER_TYPE,
                'orderby'          => 'ID',
                'order'            => 'ASC',
                'fields'           => 'ids',
                'suppress_filters' => false,
            ]);

            if ($posts === []) {
                continue;
            }

            foreach ($posts as $postId) {
                $samples[(string) $type][(int) $postId] = (string) get_permalink((int) $postId);
            }
        }

        return $samples;
    }

    /**
     * Are the URLs still what they were when the snapshot was taken?
     *
     * The check to run AFTER deactivating LearnDash, and the only one that can
     * answer the question honestly - a post type can be registered with the
     * right rewrite slug and still produce a different address, because
     * `post_type_link` gets the last word and LearnDash uses it.
     *
     * A moved URL is not cosmetic. It breaks bookmarks, search results and any
     * URL the app has cached, and it does so silently, because the new address
     * works perfectly.
     *
     * WHEN THIS CHECK IS INERT, AND SAYING SO
     *
     * While LearnDash still serves every captured type, this compares
     * LearnDash's URLs against LearnDash's own recording of them. It cannot
     * fail, and "26 of 26 unchanged" read as a clean bill of health would be
     * the same mistake that put the post types down as settled in the first
     * place: a true measurement of the wrong thing. `meaningful` says which
     * situation the site is in, and rehearse() is how the question gets a real
     * answer before the day it matters.
     *
     * READ-ONLY.
     *
     * @return array{
     *   checked:int, unchanged:int, moved:array<int, array{id:int, was:string, now:string}>,
     *   gone:int[], recorded:bool, meaningful:bool
     * }
     */
    public static function verifyUrls(): array
    {
        $stored = get_option(self::SAMPLES_OPTION, []);

        $result = [
            'checked'   => 0,
            'unchanged' => 0,
            'moved'     => [],
            'gone'      => [],
            'recorded'  => is_array($stored) && $stored !== [],

            // Only once WE are serving at least one of the captured types is
            // this comparing two different things. Until then it is LearnDash
            // measured against LearnDash.
            'meaningful' => self::$registeredByUs !== [],
        ];

        if (! is_array($stored)) {
            return $result;
        }

        foreach ($stored as $urls) {
            if (! is_array($urls)) {
                continue;
            }

            foreach ($urls as $postId => $was) {
                $postId = (int) $postId;

                if (get_post($postId) === null) {
                    $result['gone'][] = $postId;
                    continue;
                }

                $result['checked']++;
                $now = (string) get_permalink($postId);

                if ($now === (string) $was) {
                    $result['unchanged']++;
                    continue;
                }

                $result['moved'][] = ['id' => $postId, 'was' => (string) $was, 'now' => $now];
            }
        }

        return $result;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function snapshot(): array
    {
        $stored = get_option(self::SNAPSHOT_OPTION, []);

        return is_array($stored) ? $stored : [];
    }

    /**
     * Registers any captured type that nothing else has registered.
     *
     * `post_type_exists()` is the whole guard, and it is the right question:
     * not "is LearnDash installed" or "is its class loaded", but "has this
     * type already been registered by somebody". While LearnDash is active
     * this method registers nothing and changes nothing.
     */
    public static function register(): void
    {
        self::$registeredByUs = [];

        // TAXONOMIES FIRST, and the order is load-bearing rather than tidy.
        // register_post_type() is handed a `taxonomies` argument and passes it
        // to register_taxonomy_for_object_type(), which returns false for a
        // taxonomy that does not exist yet and reports nothing. Registering
        // post types first would bring them back with their taxonomies
        // silently detached: terms still in the database, attached to nothing.
        // Taxonomies first, so that register_post_type()'s `taxonomies`
        // argument finds them already present. That is tidiness rather than a
        // requirement: what actually keeps a taxonomy attached is the
        // `object_types` recorded in its own snapshot, and a test proves the
        // attachment survives on the strength of that. An earlier version of
        // this comment claimed the order was load-bearing; flipping it and
        // re-running proved otherwise.
        self::registerTaxonomies();

        // A site that never ran LearnDash has no snapshot to replay. It
        // still needs somewhere to put courses, so it gets the defaults
        // below; a site with a snapshot keeps exactly what it measured.
        $types = self::snapshot();

        if ($types === [] && self::usesDefaults()) {
            $types = self::defaults();
        }

        foreach ($types as $name => $args) {
            if (! is_string($name) || ! is_array($args) || post_type_exists($name)) {
                continue;
            }

            $result = register_post_type($name, self::withoutRandom($args));

            if (! is_wp_error($result)) {
                self::$registeredByUs[] = $name;
            }
        }

        if (self::$registeredByUs !== [] || self::$taxonomiesByUs !== []) {
            self::flushOnce(array_merge(self::$registeredByUs, self::$taxonomiesByUs));
        }
    }

    /**
     * Keeps a type out of the /random/ address WordPress 7.2 adds.
     *
     * 7.2 sends /random/ to a random published post, and when `randomable` is
     * not set it includes every publicly queryable type that has an archive -
     * which is courses here, and LearnDash's course type when it is replayed
     * from a snapshot. That is a new public address nobody chose, so it is
     * switched off unless the arguments already say otherwise. Earlier
     * versions store the extra argument on the post type object and use it
     * for nothing.
     *
     * Applied where a type is registered rather than in defaults() or the
     * snapshot, so a snapshot stays a record of what LearnDash registered and
     * rehearse() replays exactly what register() does.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function withoutRandom(array $args): array
    {
        return $args + ['randomable' => false];
    }

    /**
     * 'yes' once a site starts on the default types, so it keeps them after
     * its own courses exist; 'no' once LearnDash content was found.
     */
    public const DEFAULTS_OPTION = 'turgee_default_post_types';

    /**
     * Whether this site gets defaults(): yes once chosen, and chosen only
     * while there is no LearnDash content at all. A site with LearnDash
     * courses but no snapshot keeps the old rule - nothing is registered,
     * because inventing addresses for existing content would break links.
     */
    private static function usesDefaults(): bool
    {
        $chosen = get_option(self::DEFAULTS_OPTION);

        if ($chosen === 'yes' || $chosen === 'no') {
            return $chosen === 'yes';
        }

        // LearnDash active, even with no courses yet: its own types serve
        // the site and the migration path applies, so nothing is chosen.
        if (defined('LEARNDASH_VERSION')) {
            return false;
        }

        global $wpdb;

        $hasHistory = $wpdb->get_var($wpdb->prepare(
            'SELECT 1 FROM %i WHERE post_type IN (%s, %s, %s, %s) LIMIT 1',
            $wpdb->posts,
            'sfwd-courses',
            'sfwd-lessons',
            'sfwd-topic',
            'sfwd-quiz'
        )) !== null;

        // Remembered either way, so this query runs once per site rather
        // than on every request.
        update_option(self::DEFAULTS_OPTION, $hasHistory ? 'no' : 'yes', false);

        return ! $hasHistory;
    }

    /**
     * The course, lesson, topic and quiz types for a site with no LearnDash
     * history. Same names LearnDash uses, so content moved over from
     * LearnDash and content written here are the same kind of post, and
     * the rest of this plugin needs no second code path.
     *
     * Registered only when nothing else registered them first (see
     * register()), and never on a site that has a snapshot.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function defaults(): array
    {
        $type = static fn (string $plural, string $singular, string $slug, bool $archive, array $supports): array => [
            'labels'       => [
                'name'               => $plural,
                'singular_name'      => $singular,
                /* translators: %s: singular content type, e.g. "Course" */
                'add_new_item'       => sprintf(__('Add New %s', 'turgor-exam-engine'), $singular),
                /* translators: %s: singular content type, e.g. "Course" */
                'new_item'           => sprintf(__('New %s', 'turgor-exam-engine'), $singular),
                /* translators: %s: singular content type, e.g. "Course" */
                'edit_item'          => sprintf(__('Edit %s', 'turgor-exam-engine'), $singular),
                /* translators: %s: singular content type, e.g. "Course" */
                'view_item'          => sprintf(__('View %s', 'turgor-exam-engine'), $singular),
                /* translators: %s: plural content type, e.g. "Courses" */
                'view_items'         => sprintf(__('View %s', 'turgor-exam-engine'), $plural),
                /* translators: %s: plural content type, e.g. "Courses" */
                'all_items'          => sprintf(__('All %s', 'turgor-exam-engine'), $plural),
                /* translators: %s: plural content type, e.g. "Courses" */
                'search_items'       => sprintf(__('Search %s', 'turgor-exam-engine'), $plural),
                /* translators: %s: plural content type, e.g. "Courses" */
                'not_found'          => sprintf(__('No %s found.', 'turgor-exam-engine'), $plural),
                /* translators: %s: plural content type, e.g. "Courses" */
                'not_found_in_trash' => sprintf(__('No %s found in Trash.', 'turgor-exam-engine'), $plural),
                /* translators: %s: singular content type, e.g. "Course" */
                'item_published'     => sprintf(__('%s published.', 'turgor-exam-engine'), $singular),
                /* translators: %s: singular content type, e.g. "Course" */
                'item_updated'       => sprintf(__('%s updated.', 'turgor-exam-engine'), $singular),
            ],
            'public'       => true,
            'show_ui'      => true,
            // Menu::addMenu() lists each type under this plugin's own menu.
            'show_in_menu' => false,
            'show_in_rest' => true,
            'has_archive'  => $archive ? $slug : false,
            'rewrite'      => ['slug' => $slug, 'with_front' => false],
            'supports'     => $supports,
        ];

        $names = Types::names();

        return [
            $names['course'] => $type(__('Courses', 'turgor-exam-engine'), __('Course', 'turgor-exam-engine'), 'courses', true, ['title', 'editor', 'author', 'thumbnail', 'excerpt', 'revisions']),
            $names['lesson'] => $type(__('Lessons', 'turgor-exam-engine'), __('Lesson', 'turgor-exam-engine'), 'lessons', false, ['title', 'editor', 'author', 'thumbnail', 'revisions']),
            $names['topic']  => $type(__('Sub-lessons', 'turgor-exam-engine'), __('Sub-lesson', 'turgor-exam-engine'), 'topic', false, ['title', 'editor', 'author', 'thumbnail', 'revisions']),
            $names['quiz']   => $type(__('Quizzes', 'turgor-exam-engine'), __('Quiz', 'turgor-exam-engine'), 'quizzes', false, ['title', 'editor', 'author', 'revisions']),
        ];
    }

    private static function registerTaxonomies(): void
    {
        self::$taxonomiesByUs = [];

        foreach (self::taxonomySnapshot() as $name => $args) {
            if (! is_string($name) || ! is_array($args) || taxonomy_exists($name)) {
                continue;
            }

            $objectTypes = $args['object_types'] ?? [];
            unset($args['object_types']);

            $result = register_taxonomy($name, $objectTypes, $args);

            if (! is_wp_error($result)) {
                self::$taxonomiesByUs[] = $name;
            }
        }
    }

    /**
     * Rebuilds the rewrite rules, once per change.
     *
     * A type registered on this request contributes rules that the cached
     * `rewrite_rules` option does not contain, so its URLs 404 until something
     * flushes. Nothing else on the site is going to, because from WordPress's
     * point of view no plugin was just activated.
     *
     * The hash covers WHICH types we registered as well as the snapshot, so
     * the flush happens again on the day LearnDash is deactivated and this
     * class starts serving types it was previously standing aside for.
     *
     * @param string[] $registered
     */
    private static function flushOnce(array $registered): void
    {
        sort($registered);

        $fingerprint = md5((string) wp_json_encode([self::snapshot(), $registered]));

        if (get_option(self::FLUSHED_OPTION) === $fingerprint) {
            return;
        }

        flush_rewrite_rules(false);

        update_option(self::FLUSHED_OPTION, $fingerprint, false);
    }

    /**
     * What would happen to URLs if LearnDash were switched off right now.
     *
     * @return array{
     *   captured:int, captured_at_names:string[], missing:string[],
     *   registered_by_us:string[], held_by_others:string[], ready:bool
     * }
     */
    public static function status(): array
    {
        $snapshot = self::snapshot();

        $ours   = [];
        $theirs = [];

        foreach (array_keys($snapshot) as $name) {
            $object = get_post_type_object((string) $name);

            if ($object === null) {
                continue;
            }

            if (in_array((string) $name, self::$registeredByUs, true)) {
                $ours[] = (string) $name;
            } else {
                $theirs[] = (string) $name;
            }
        }

        $missing = [];

        foreach (self::KNOWN as $name) {
            if (! isset($snapshot[$name]) && post_type_exists($name)) {
                $missing[] = $name;
            }
        }

        return [
            'captured'          => count($snapshot),
            'captured_at_names' => array_map('strval', array_keys($snapshot)),
            'missing'           => $missing,
            'registered_by_us'  => $ours,
            'held_by_others'    => $theirs,

            // Ready means: if LearnDash vanished on the next request, every
            // type it currently provides would still be registered.
            'ready'             => $snapshot !== [] && $missing === [],
        ];
    }

    /**
     * Answers "would the URLs survive?" today, without deactivating anything.
     *
     * WHY A REHEARSAL AND NOT A REASSURANCE
     *
     * verifyUrls() cannot fail while LearnDash is still serving the types - it
     * compares LearnDash's URLs with LearnDash's own recording of them. The
     * real question only gets asked on the day LearnDash is switched off, and
     * that is the worst possible moment to discover the answer is no.
     *
     * So this takes LearnDash out of play for the duration of ONE admin
     * request: its post types are unregistered, its `post_type_link` filters
     * are lifted, the captured snapshot is registered in their place, and the
     * sampled permalinks are recomputed. Everything is put back in a finally,
     * and nothing is persisted - the next request rebuilds the registry from
     * scratch as it always does.
     *
     * LIFTING THE FILTERS IS THE POINT
     *
     * Leaving them attached would be the comfortable mistake. LearnDash builds
     * its nested course-step URLs in `post_type_link`, and those filters go
     * away with the plugin. A rehearsal that kept them would reproduce the
     * right URLs by using the very code that is about to disappear, and would
     * report success in exactly the case that fails.
     *
     * @return array{
     *   ran:bool, reason:string, types:int, taxonomies:int, checked:int,
     *   unchanged:int, moved:array<int, array{id:int, was:string, now:string}>,
     *   coverage:array<string, array{checked:int, total:int}>,
     *   terms:array{checked:int, moved:array<int, array{id:int, was:string, now:string}>}
     * }
     */
    public static function rehearse(): array
    {
        global $wp_post_types, $wp_rewrite, $wp_filter, $wp;

        $snapshot   = self::snapshot();
        $taxonomies = self::taxonomySnapshot();

        if ($snapshot === []) {
            return [
                'ran'        => false,
                'reason'     => 'Nothing captured yet. Capture the registration first.',
                'informative' => false,
                'types'      => 0,
                'taxonomies' => 0,
                'checked'    => 0,
                'unchanged'  => 0,
                'moved'      => [],
                'coverage'   => [],
                'terms'      => ['checked' => 0, 'moved' => []],
            ];
        }

        // BOTH SIDES MEASURED IN THIS REQUEST, rather than compared against
        // the stored samples.
        //
        // The stored samples are five per type, oldest first - enough to catch
        // a whole type's scheme moving, and blind to a scheme that varies
        // WITHIN a type. LearnDash can produce a nested URL for a step that
        // belongs to a course and a flat one for a step that does not, and the
        // five oldest posts are exactly the sample most likely to be uniform.
        //
        // Reading the "before" here instead costs one extra pass and removes
        // the sampling assumption entirely.
        $before   = self::livePermalinks(array_keys($snapshot));
        $coverage = $before['coverage'];
        $termsB   = self::liveTermLinks(array_keys($taxonomies));

        // Everything mutated by unregister_post_type()/register_post_type(),
        // saved by value. $wp_rewrite is cloned because its permastructs are
        // arrays on the object, and an unclone would be the same object.
        $savedTypes    = $wp_post_types;
        $savedFeatures = $GLOBALS['_wp_post_type_features'] ?? [];
        $savedRewrite  = clone $wp_rewrite;
        $savedFilters  = $wp_filter['post_type_link'] ?? null;
        $savedTermLink = $wp_filter['term_link'] ?? null;
        $savedTaxes    = $GLOBALS['wp_taxonomies'] ?? [];
        $savedQueryVar = $wp instanceof \WP ? $wp->public_query_vars : null;

        $result = [
            'ran'        => true,
            'reason'     => '',
            'informative' => self::$registeredByUs === [],
            'types'      => 0,
            'taxonomies' => 0,
            'checked'    => 0,
            'unchanged'  => 0,
            'moved'      => [],
            'coverage'   => $coverage,
            'terms'      => ['checked' => 0, 'moved' => []],
        ];

        try {
            // Both filters lifted. LearnDash builds its nested course-step
            // URLs in post_type_link and its term URLs can be filtered the
            // same way; leaving either attached would reproduce the right
            // address using the very code that is about to disappear, and
            // report success in exactly the case that fails.
            unset($wp_filter['post_type_link'], $wp_filter['term_link']);

            foreach (array_keys($taxonomies) as $name) {
                if (taxonomy_exists((string) $name)) {
                    unregister_taxonomy((string) $name);
                }
            }

            foreach (array_keys($snapshot) as $name) {
                if (post_type_exists((string) $name)) {
                    unregister_post_type((string) $name);
                }
            }

            foreach ($taxonomies as $name => $args) {
                if (! is_string($name) || ! is_array($args)) {
                    continue;
                }

                $objectTypes = $args['object_types'] ?? [];
                unset($args['object_types']);

                if (! is_wp_error(register_taxonomy($name, $objectTypes, $args))) {
                    $result['taxonomies']++;
                }
            }

            foreach ($snapshot as $name => $args) {
                if (is_string($name) && is_array($args) && ! is_wp_error(register_post_type($name, self::withoutRandom($args)))) {
                    $result['types']++;
                }
            }

            $after = self::livePermalinks(array_keys($snapshot));

            foreach ($before['urls'] as $postId => $was) {
                if (! isset($after['urls'][$postId])) {
                    continue;
                }

                $result['checked']++;

                if ($after['urls'][$postId] === $was) {
                    $result['unchanged']++;
                    continue;
                }

                $result['moved'][] = [
                    'id'  => (int) $postId,
                    'was' => (string) $was,
                    'now' => (string) $after['urls'][$postId],
                ];
            }

            $termsA = self::liveTermLinks(array_keys($taxonomies));

            foreach ($termsB as $termId => $was) {
                if (! isset($termsA[$termId])) {
                    continue;
                }

                $result['terms']['checked']++;

                if ($termsA[$termId] !== $was) {
                    $result['terms']['moved'][] = [
                        'id'  => (int) $termId,
                        'was' => (string) $was,
                        'now' => (string) $termsA[$termId],
                    ];
                }
            }
        } finally {
            $wp_post_types                     = $savedTypes;
            $GLOBALS['wp_taxonomies']          = $savedTaxes;
            $GLOBALS['_wp_post_type_features'] = $savedFeatures;
            $wp_rewrite                        = $savedRewrite;

            foreach (['post_type_link' => $savedFilters, 'term_link' => $savedTermLink] as $hook => $saved) {
                if ($saved !== null) {
                    $wp_filter[$hook] = $saved;
                } else {
                    unset($wp_filter[$hook]);
                }
            }

            if ($savedQueryVar !== null && $wp instanceof \WP) {
                $wp->public_query_vars = $savedQueryVar;
            }
        }

        $moved = count($result['moved']) + count($result['terms']['moved']);

        $result['reason'] = $moved === 0
            ? 'Every URL is identical with LearnDash out of the picture.'
            : sprintf('%d URL(s) would move.', $moved);

        return $result;
    }

    /**
     * Every published post's permalink, per type, up to the cap.
     *
     * Post objects rather than IDs, because get_permalink() on a bare ID costs
     * a query each and this runs twice over the whole site.
     *
     * @param array<int, int|string> $types
     * @return array{urls:array<int, string>, coverage:array<string, array{checked:int, total:int}>}
     */
    private static function livePermalinks(array $types): array
    {
        $urls     = [];
        $coverage = [];

        foreach ($types as $type) {
            $type = (string) $type;

            $total = (int) wp_count_posts($type)->publish;
            $posts = self::sampleOf($type, $total);

            foreach ($posts as $post) {
                $urls[(int) $post->ID] = (string) get_permalink($post);
            }

            $coverage[$type] = ['checked' => count($posts), 'total' => $total];
        }

        return ['urls' => $urls, 'coverage' => $coverage];
    }

    /**
     * Every published post of a type, or a sample spread across its ID range.
     *
     * The spread matters more than the size. LearnDash's URL shape can change
     * with a settings change or an upgrade, which splits a site's history into
     * a before and an after - and the oldest N posts sit entirely on one side
     * of that line. Oldest, newest and a middle slice put the sample on both.
     *
     * The SAME posts must come back on the second pass, or the comparison is
     * between two different sets. The middle slice is therefore taken at a
     * fixed offset rather than randomly.
     *
     * @return \WP_Post[]
     */
    private static function sampleOf(string $type, int $total): array
    {
        /**
         * Filters how many posts per type the rehearsal compares.
         *
         * A site with far more content than this one may want it lower; the
         * tests set it low enough to exercise the sampling without creating a
         * thousand posts.
         *
         * @param int    $cap  Maximum posts per type.
         * @param string $type Post type being sampled.
         */
        $cap = (int) apply_filters('turgee_post_type_rehearsal_cap', self::REHEARSAL_CAP, $type);
        $cap = max(3, $cap);

        $query = static fn (int $number, int $offset, string $order): array => (array) get_posts([
            'post_type'        => $type,
            'post_status'      => 'publish',
            'posts_per_page'   => $number,
            'offset'           => $offset,
            'orderby'          => 'ID',
            'order'            => $order,
            'suppress_filters' => false,
        ]);

        if ($total <= $cap) {
            return $query($cap, 0, 'ASC');
        }

        $slice  = intdiv($cap, 3);
        $middle = max(0, intdiv($total, 2) - intdiv($slice, 2));

        $posts = array_merge(
            $query($slice, 0, 'ASC'),
            $query($slice, $middle, 'ASC'),
            $query($cap - (2 * $slice), 0, 'DESC')
        );

        // Keyed by ID: the three slices can overlap on a small enough total,
        // and counting a post twice would inflate the coverage figure.
        $unique = [];

        foreach ($posts as $post) {
            $unique[(int) $post->ID] = $post;
        }

        return array_values($unique);
    }

    /**
     * @param array<int, int|string> $taxonomies
     * @return array<int, string>
     */
    private static function liveTermLinks(array $taxonomies): array
    {
        $links = [];

        foreach ($taxonomies as $taxonomy) {
            if (! taxonomy_exists((string) $taxonomy)) {
                continue;
            }

            $terms = get_terms([
                'taxonomy'   => (string) $taxonomy,
                'hide_empty' => false,
                'number'     => self::REHEARSAL_CAP,
            ]);

            if (is_wp_error($terms)) {
                continue;
            }

            foreach ($terms as $term) {
                $link = get_term_link($term);

                if (! is_wp_error($link)) {
                    $links[(int) $term->term_id] = (string) $link;
                }
            }
        }

        return $links;
    }

    /**
     * What register() actually stood up on this request.
     *
     * RECORDED, not inferred. There is no reliable way to look at a registered
     * post type and tell who registered it - the object carries no provenance -
     * so the only honest answer is the one written down at the moment it
     * happened. Empty before register() has run, which is why status() is only
     * meaningful from `init` onwards.
     *
     * @var string[]
     */
    private static array $registeredByUs = [];

    /** @var string[] */
    private static array $taxonomiesByUs = [];
}
