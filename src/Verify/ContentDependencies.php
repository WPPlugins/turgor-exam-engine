<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Content\ElementorWidgets;
use Turgor\LMS\Content\Shortcodes;

/**
 * What in the SITE'S CONTENT stops working when LearnDash is removed?
 *
 * THE GAP THE REHEARSAL CANNOT REACH
 *
 * PostTypes::rehearse() proved the addresses survive - 1,582 URLs identical
 * with LearnDash's post types, taxonomies and permalink filters out of play.
 * That is about where a page LIVES. It says nothing about what is written
 * INSIDE one.
 *
 * Two things get embedded in content and are invisible to every check built so
 * far:
 *
 *   SHORTCODES. `[ld_course_list]` in a page renders a course list while
 *   LearnDash is active. Deactivate it and WordPress does not error, does not
 *   warn, and does not hide the tag - an unregistered shortcode is printed as
 *   literal text. The page still loads, still returns 200, and shows
 *   "[ld_course_list]" to a customer.
 *
 *   ELEMENTOR WIDGETS. This site builds lessons in Elementor and 82 of them
 *   use it. LearnDash ships Elementor widgets, and a widget whose type is no
 *   longer registered is skipped silently on render - the section simply is
 *   not there. That is worse than the shortcode case, because nothing appears
 *   where something used to be and no text betrays it.
 *
 * NOTHING HERE IS HARDCODED
 *
 * The list of LearnDash shortcodes is not written into this file. WordPress
 * keeps every registered shortcode in $shortcode_tags with its callback, and a
 * callback can be traced back through reflection to the FILE that defined it.
 * A tag whose handler lives inside the LearnDash plugin directory is
 * LearnDash's, whatever it happens to be called - which also catches the ones
 * added by LearnDash add-ons that this code has never heard of.
 *
 * That matters more than usual here: this programme has been wrong four times
 * by guessing at LearnDash's internals, and a hardcoded shortcode list would
 * report "nothing to worry about" for every tag it forgot.
 *
 * READ-ONLY.
 */
final class ContentDependencies
{
    /**
     * Widgets that can only render if some post type has content in it.
     *
     * WHY THIS CATEGORY EXISTS AT ALL, AND WHY IT IS EMPTY NOW
     *
     * `ld-course-certificate` used to be the one entry here. The report had it
     * down as breakage on 7 course pages, and the advice that followed was
     * "delete it from the template" - both one question short. LearnDash's own
     * certificate widget renders a download link when a certificate is
     * ASSIGNED to the course via an `sfwd-certificates` post, and this site had
     * none - measured, not assumed: the switch-off rehearsal reported
     * sfwd-certificates as 0 of 0 published. So the widget rendered nothing,
     * and removing LearnDash would have taken away a section that was already
     * empty rather than the "7 pages lose a section, silently" the reference
     * search implied.
     *
     * That measurement is now moot rather than wrong: Render\Certificate
     * replaced the widget with a real one, scoped directly with the site owner after
     * "Basket vs. Dash" flagged the gap - name, course, completion date, read
     * from turgee_course_progress_cache/turgee_progress rather than from an
     * sfwd-certificates post at all. It has no post-type dependency to check,
     * so there is nothing left to list here. Kept as a category (rather than
     * deleted outright) because the shape - a widget whose content depends on
     * a post type this site may or may not have populated - is a real one a
     * future widget could hit again.
     *
     * @var array<string, string>
     */
    private const NEEDS_CONTENT = [];

    /**
     * Elementor's own words for what a template IS.
     *
     * These are template KINDS, not post types it renders. The overlap that
     * matters is `page`: it is both one of these and a registered post type,
     * and reading it as the latter turned two reusable layouts into a claim
     * that 71 pages were about to break.
     *
     * A reusable layout renders where somebody inserted it. Where that is
     * cannot be read from the template, so it is reported as unknown rather
     * than as everything or as nothing.
     */
    private const ELEMENTOR_KINDS = [
        // Reusable layouts: rendered where somebody inserted them and nowhere
        // else, so their reach cannot be read off the template at all.
        'page', 'post', 'section', 'container', 'widget', 'popup', 'kit',
        'loop-item', 'loop-item-product',

        // Theme-builder templates: these DO apply broadly, but through
        // `_elementor_conditions`, which is read separately. One with no
        // conditions is attached to nothing yet.
        'header', 'footer', 'single', 'single-post', 'single-page', 'archive',
        'search-results', 'error-404', 'product', 'product-archive',
    ];

    /**
     * The reusable half of the list above.
     *
     * The split is only about how the report READS, and it matters: a
     * theme-builder template with no conditions is genuinely unattached, while
     * a reusable layout with no conditions is entirely normal and says nothing
     * either way. Calling both "unknown" is true and useless; calling both
     * "inserted by hand" is false for half of them.
     */
    private const ELEMENTOR_REUSABLE = [
        'page', 'post', 'section', 'container', 'widget', 'popup', 'kit',
        'loop-item', 'loop-item-product',
    ];

    /**
     * @return array{
     *   plugin_dir:string|null,
     *   shortcodes:array<int, array{tag:string, source:string, used:int, samples:array<int, array{id:int, type:string, title:string}>}>,
     *   registered:int,
     *   used_total:int,
     *   elementor:array<string, mixed>,
     *   severity:string
     * }
     */
    public static function run(int $sampleLimit = 5): array
    {
        $pluginDir = self::learnDashDirectory();

        $shortcodes = self::shortcodes($pluginDir, $sampleLimit);
        $elementor  = self::elementor($sampleLimit);

        $usedTotal = array_sum(array_column($shortcodes, 'used'));

        // Used AND not supplied. A shortcode we answer to is still "in the
        // content" - it just is not a problem any more.
        $unansweredShortcodes = array_values(array_map(
            static fn (array $s): string => $s['tag'],
            array_filter(
                $shortcodes,
                static fn (array $s): bool => $s['used'] > 0 && ! $s['supplied']
            )
        ));

        $uncovered = array_values(array_unique(array_merge(
            ...array_column($elementor['pages'], 'uncovered')
        )));

        return [
            'plugin_dir' => $pluginDir,
            'shortcodes' => $shortcodes,
            'registered' => count($shortcodes),
            'used_total' => $usedTotal,
            'elementor'  => $elementor,
            'uncovered'  => $uncovered,
            'unanswered_shortcodes' => $unansweredShortcodes,

            // Severity is about what is still UNANSWERED, not about what is
            // present. A widget or shortcode we supply is not a blocker any
            // more, and a report that says otherwise trains its reader to
            // ignore it.
            'severity'   => $unansweredShortcodes === [] && $uncovered === [] ? 'handled' : 'blocks',
        ];
    }

    /**
     * The LearnDash shortcodes this site's content actually uses, with how
     * many posts use each. Empty while LearnDash is not active - its
     * shortcodes are only known while it has registered them.
     *
     * @return array<string, int> tag => number of posts using it
     */
    public static function usedLearnDashShortcodes(): array
    {
        $used = [];

        foreach (self::shortcodes(self::learnDashDirectory(), 0) as $shortcode) {
            if ($shortcode['used'] > 0) {
                $used[$shortcode['tag']] = $shortcode['used'];
            }
        }

        return $used;
    }

    /**
     * Where LearnDash's code lives, found from a function it defines rather
     * than from a path written down here.
     *
     * A path constant would be wrong on any site that installs the plugin
     * under a different directory name, and would silently make every
     * shortcode below look like somebody else's.
     */
    private static function learnDashDirectory(): ?string
    {
        foreach (['learndash_get_post_type_slug', 'learndash_get_course_id', 'SFWD_LMS'] as $symbol) {
            try {
                if (function_exists($symbol)) {
                    $file = (new \ReflectionFunction($symbol))->getFileName();
                } elseif (class_exists($symbol)) {
                    $file = (new \ReflectionClass($symbol))->getFileName();
                } else {
                    continue;
                }
            } catch (\Throwable $e) {
                // Throwable, not ReflectionException. class_exists() can fire
                // an autoloader, and an autoloader can raise anything at all -
                // on a site with dozens of plugins that is not a hypothetical.
                // Failing to locate LearnDash is a reason to try the next
                // symbol, never a reason to take the whole report down.
                continue;
            }

            if (! is_string($file) || $file === '') {
                continue;
            }

            // Walk up to the plugin root: .../plugins/sfwd-lms/includes/x.php
            // becomes .../plugins/sfwd-lms.
            $normalised = str_replace('\\', '/', $file);
            $marker     = '/plugins/';
            $position   = strpos($normalised, $marker);

            if ($position === false) {
                continue;
            }

            $after = substr($normalised, $position + strlen($marker));
            $slug  = explode('/', $after)[0] ?? '';

            if ($slug !== '') {
                return substr($normalised, 0, $position + strlen($marker)) . $slug;
            }
        }

        return null;
    }

    /**
     * Every registered shortcode whose handler is defined inside LearnDash.
     *
     * @return array<int, array{tag:string, source:string, used:int, samples:array<int, array{id:int, type:string, title:string}>}>
     */
    private static function shortcodes(?string $pluginDir, int $sampleLimit): array
    {
        global $shortcode_tags;

        if ($pluginDir === null || ! is_array($shortcode_tags)) {
            return [];
        }

        $found = [];

        foreach ($shortcode_tags as $tag => $callback) {
            $file = self::fileOf($callback);

            if ($file === null || ! str_starts_with(str_replace('\\', '/', $file), $pluginDir)) {
                continue;
            }

            $usage = self::usage((string) $tag, $sampleLimit);

            $found[] = [
                'tag'      => (string) $tag,
                'source'   => basename($file),
                'used'     => $usage['count'],
                'samples'  => $usage['samples'],

                // Same reason as the widgets: without this the shortcode half
                // of the report can never reach zero either, and half a
                // checklist is not one.
                'supplied' => array_key_exists((string) $tag, Shortcodes::supplies()),
            ];
        }

        // Used ones first: an unused shortcode is a curiosity, a used one is a
        // page that breaks.
        usort($found, static fn (array $a, array $b): int => $b['used'] <=> $a['used'] ?: strcmp($a['tag'], $b['tag']));

        return $found;
    }

    /**
     * @param callable|mixed $callback
     */
    private static function fileOf($callback): ?string
    {
        try {
            if (is_string($callback) && str_contains($callback, '::')) {
                [$class, $method] = explode('::', $callback, 2);

                return (new \ReflectionMethod($class, $method))->getFileName() ?: null;
            }

            if (is_string($callback) && function_exists($callback)) {
                return (new \ReflectionFunction($callback))->getFileName() ?: null;
            }

            if ($callback instanceof \Closure) {
                return (new \ReflectionFunction($callback))->getFileName() ?: null;
            }

            if (is_array($callback) && count($callback) === 2 && (is_object($callback[0]) || is_string($callback[0]))) {
                return (new \ReflectionMethod($callback[0], (string) $callback[1]))->getFileName() ?: null;
            }

            if (is_object($callback) && method_exists($callback, '__invoke')) {
                return (new \ReflectionMethod($callback, '__invoke'))->getFileName() ?: null;
            }
        } catch (\Throwable $e) {
            // Throwable rather than ReflectionException. A shortcode callback
            // is whatever some plugin passed to add_shortcode(), which is not
            // guaranteed to be callable at all - casting a nonsense element to
            // string raises an Error, not a ReflectionException, and one bad
            // callback registered by any plugin on the site would otherwise
            // take down a report about a different plugin entirely.
            return null;
        }

        return null;
    }

    /**
     * Where a shortcode actually appears in published content.
     *
     * Matches `[tag]`, `[tag ` and `[tag]`-with-attributes, but NOT `[tagfoo]`
     * - without that a search for `[ld_quiz` would count every `[ld_quiz_list]`
     * as well and overstate the problem.
     *
     * @return array{count:int, samples:array<int, array{id:int, type:string, title:string}>}
     */
    private static function usage(string $tag, int $sampleLimit): array
    {
        global $wpdb;

        $closing   = '%' . $wpdb->esc_like('[' . $tag . ']') . '%';
        $withAttrs = '%' . $wpdb->esc_like('[' . $tag . ' ') . '%';

        $count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i
              WHERE post_status = 'publish'
                AND (post_content LIKE %s OR post_content LIKE %s)",
            $wpdb->posts,
            $closing,
            $withAttrs
        ));

        if ($count === 0) {
            return ['count' => 0, 'samples' => []];
        }

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_type, post_title FROM %i
              WHERE post_status = 'publish'
                AND (post_content LIKE %s OR post_content LIKE %s)
              ORDER BY ID ASC
              LIMIT %d",
            $wpdb->posts,
            $closing,
            $withAttrs,
            $sampleLimit
        ));

        return [
            'count'   => $count,
            'samples' => array_map(
                static fn ($row): array => [
                    'id'    => (int) $row->ID,
                    'type'  => (string) $row->post_type,
                    'title' => (string) $row->post_title,
                ],
                $rows
            ),
        ];
    }

    /**
     * Elementor pages carrying a LearnDash widget.
     *
     * Worse than a stray shortcode, because the failure is silence: Elementor
     * skips a widget whose type is not registered, so the section vanishes and
     * nothing on the page says anything was ever there.
     *
     * The widget types are read out of the stored JSON rather than listed,
     * for the same reason the shortcodes are.
     *
     * @return array<string, mixed>
     */
    private static function elementor(int $sampleLimit): array
    {
        global $wpdb;

        // WHAT WE CAN ALREADY ANSWER FOR.
        //
        // Without this the report is a list of problems that never shrinks. It
        // prompted the work of building replacements and then had no way to
        // show any of it landing - it would still have said "every item above
        // needs a replacement" with every item replaced. A checklist that
        // cannot reach zero is not a checklist.
        $supplied = array_keys(ElementorWidgets::supplies());
        $inert    = self::inertWidgets();

        // An inert widget is not a problem to solve. Treating it as answered
        // is what lets the count reach zero honestly, rather than by somebody
        // editing a template to remove a section that was already empty.
        $answered = array_merge($supplied, array_keys($inert));

        $result = [
            'scanned'     => 0,
            'affected'    => 0,
            'widgets'     => [],
            'supplied'    => $supplied,
            'inert'       => $inert,
            'pages'       => [],
            'unscannable' => [],

            // Posts that would lose a section because a TEMPLATE they render
            // through carries a LearnDash widget, keyed by post type. See
            // describe() - this is the number the affected-page count hides.
            'reach'       => [],
        ];

        // IN BATCHES, because _elementor_data is not a small column. A page
        // built in Elementor stores its entire layout as JSON in one row, and
        // this site has 82 of them plus whatever else uses the builder.
        // Selecting every blob at once is a query that works perfectly on a
        // test fixture and exhausts memory on the real site - which is the
        // shape of failure this whole programme keeps meeting.
        $batch  = 25;
        $offset = 0;

        while (true) {
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                "SELECT p.ID, p.post_title, p.post_type, m.meta_value
                   FROM %i m
                   JOIN %i p ON p.ID = m.post_id
                  WHERE m.meta_key = '_elementor_data'
                    AND p.post_status = 'publish'
                  ORDER BY p.ID ASC
                  LIMIT %d OFFSET %d",
                $wpdb->postmeta,
                $wpdb->posts,
                $batch,
                $offset
            ));

            if ($rows === []) {
                break;
            }

            foreach ($rows as $row) {
                $result['scanned']++;

                // preg_match_all returns FALSE rather than throwing when a
                // subject exceeds pcre.backtrack_limit, and an Elementor blob
                // is exactly the kind of subject that can. False and "no
                // matches" are both simply "nothing to report" here, which is
                // why the check is loose - but it means a blob too large to
                // scan is counted as scanned and clean. Recorded rather than
                // hidden: see `unscannable`.
                $matched = preg_match_all(
                    '/"widgetType"\s*:\s*"((?:ld|learndash)[\w-]*)"/i',
                    (string) $row->meta_value,
                    $matches
                );

                if ($matched === false) {
                    $result['unscannable'][] = (int) $row->ID;
                    continue;
                }

                if ($matched === 0) {
                    continue;
                }

                $result['affected']++;

                $used = [];

                foreach ($matches[1] as $widget) {
                    $widget = (string) $widget;

                    $result['widgets'][$widget] = ($result['widgets'][$widget] ?? 0) + 1;
                    $used[$widget]              = true;
                }

                // EVERY affected page, not a sample of them. Seven is a number
                // somebody can read; the reason it must be complete is below.
                $page = self::describe($row);

                $page['widgets']   = array_keys($used);
                $page['uncovered'] = array_values(array_diff($page['widgets'], $answered));

                // COVERED PER PAGE, not per widget. A template carrying two
                // LearnDash widgets is only safe once BOTH are answered for -
                // supplying one of them and calling the page fixed is how a
                // checklist turns into false comfort.
                $page['covered'] = $page['uncovered'] === [];

                $result['pages'][] = $page;
            }

            unset($rows);

            $offset += $batch;
        }

        // A template is not a page. It is every page rendered through it, and
        // counting it as one is the difference between "7 pages need editing"
        // and "every course, lesson, topic and quiz on the site loses a
        // section".
        //
        // Only UNCOVERED pages count toward the reach. Once every LearnDash
        // widget on a template is answered for, the posts it renders are no
        // longer at risk, and a report that kept counting them would never
        // reach zero - which is the same as having no report.
        foreach ($result['pages'] as $page) {
            if ($page['covered']) {
                continue;
            }

            foreach ($page['applies_to'] as $postType) {
                if (isset($result['reach'][$postType])) {
                    continue;
                }

                $counts = wp_count_posts($postType);

                $result['reach'][$postType] = $counts === null ? 0 : (int) $counts->publish;
            }
        }

        arsort($result['widgets']);

        return $result;
    }

    /**
     * Widgets that have nothing to render because the content they render is
     * not on this site.
     *
     * The value is the reason, in words, because a bare "inert" flag would be
     * a claim somebody has to take on trust. It carries the count it was
     * decided from, so a reader can see it is a measurement.
     *
     * @return array<string, string>
     */
    private static function inertWidgets(): array
    {
        $inert = [];

        foreach (self::NEEDS_CONTENT as $widget => $postType) {
            if (! post_type_exists($postType)) {
                continue;
            }

            $counts    = wp_count_posts($postType);
            $published = $counts === null ? 0 : (int) $counts->publish;

            if ($published === 0) {
                $inert[$widget] = sprintf(
                    'renders nothing: %s has 0 published posts, so there is no content for it '
                    . 'to show. Removing LearnDash takes away a section that is already empty.',
                    $postType
                );
            }
        }

        return $inert;
    }

    /**
     * What one affected Elementor document actually is.
     *
     * WHY THE POST TYPE MATTERS MORE THAN THE TITLE
     *
     * The first version of this report said "7 published pages carry a
     * LearnDash widget" and listed their titles. Four of those titles were
     * "LearnDash Single Course", "... Single Lesson", "... Single Quiz" and
     * "... Single Topic" - and those are not pages. They are Elementor
     * theme-builder templates, stored as `elementor_library` posts, which
     * render EVERY post of the type they are attached to.
     *
     * So the honest figure is not 7. It is 7 documents, some of which are
     * templates, and a template's blast radius is every post it applies to. A
     * report that says 7 invites someone to open 7 pages and fix them; the
     * fourth one they open is a template whose missing widget affects 355
     * quizzes.
     *
     * TWO BINDING MECHANISMS, AND ASSUMING ONE OF THEM WAS A REAL MISTAKE
     *
     * The first version read only `_elementor_conditions`, which holds strings
     * like "include/singular/sfwd-lessons". Against this site it found none on
     * any of the four LearnDash templates and reported, in as many words, that
     * they "reach nobody".
     *
     * That was an affirmative false reassurance - strictly worse than the
     * vague count it replaced, because it invited someone to skip them. Their
     * `_elementor_template_type` is `sfwd-courses`, `sfwd-lessons`, `sfwd-quiz`
     * and `sfwd-topic`. Elementor's own theme-builder types are `single`,
     * `archive`, `page` and so on, so a type naming a LearnDash post type is
     * LearnDash's own Elementor integration - and that is selected in
     * LearnDash's settings, not through Elementor's display conditions. There
     * were no conditions to find because conditions are not what binds them.
     *
     * So the template type is now read as a binding in its own right, and
     * `bound_by` says which mechanism was found. An unbound template is
     * reported as UNKNOWN rather than as harmless: whether it is live is a
     * question about another plugin's settings, and the fail-safe direction
     * for "is this page about to lose its content" is to assume it might.
     *
     * A `references` search was tried here and REMOVED, one run after it was
     * added. The idea was to find the option or meta row that names a
     * template's ID, on the reasoning that a live template must be named
     * somewhere. Against the real site every hit was a coincidence:
     * `ld_quiz_questions` and `question_pro_id` are serialized ID lists that
     * legitimately contain the number, `_wp_attached_file` has digits in
     * filenames, and Elementor's cached remote-info options are large JSON
     * blobs. A digit-boundary check does not help, because `i:5074;` inside a
     * serialized array IS a standalone number.
     *
     * There is no way to tell "this row binds the template" from "this row
     * contains that integer", so the search could only ever produce noise
     * dressed as evidence - and a report full of noise is one nobody reads.
     *
     * @return array{
     *   id:int, title:string, post_type:string, template:string|null,
     *   applies_to:string[], bound_by:string
     * }
     */
    private static function describe(object $row): array
    {
        $postId   = (int) $row->ID;
        $postType = (string) $row->post_type;

        $described = [
            'id'         => $postId,
            'title'      => (string) $row->post_title,
            'post_type'  => $postType,
            'template'   => null,
            'applies_to' => [],
            'bound_by'   => 'content',
        ];

        if ($postType !== 'elementor_library') {
            return $described;
        }

        $templateType = get_post_meta($postId, '_elementor_template_type', true);
        $templateType = is_string($templateType) && $templateType !== '' ? $templateType : 'unknown';

        $described['template'] = $templateType;
        $described['bound_by'] = 'unknown';

        // BINDING 1: Elementor's display conditions.
        $conditions = get_post_meta($postId, '_elementor_conditions', true);

        if (is_array($conditions)) {
            foreach ($conditions as $condition) {
                $parts = explode('/', (string) $condition);

                // Exactly three segments. A fourth names ONE specific post -
                // "include/singular/sfwd-lessons/1234" - and reading the third
                // segment regardless would turn a single-post override into a
                // claim about all 194.
                if (count($parts) === 3 && $parts[1] === 'singular' && post_type_exists($parts[2])) {
                    $described['applies_to'][] = $parts[2];
                    $described['bound_by']     = 'elementor conditions';
                }
            }
        }

        // BINDING 2: the template type IS a post type, which is how LearnDash's
        // Elementor integration attaches a template.
        //
        // ELEMENTOR'S OWN TEMPLATE KINDS ARE NOT A BINDING, and one of them is
        // called `page`. post_type_exists('page') is true, so the first version
        // of this rule read "page" as "every page on the site" and reported 71
        // posts at risk from two reusable layouts. A reusable layout renders
        // where somebody inserted it and nowhere else.
        //
        // The test is therefore "a post type that is not one of Elementor's own
        // words". LearnDash's templates carry `sfwd-courses`, `sfwd-lessons`,
        // `sfwd-quiz`, `sfwd-topic` - custom types, none of which collide.
        if (post_type_exists($templateType) && ! in_array($templateType, self::ELEMENTOR_KINDS, true)) {
            $described['applies_to'][] = $templateType;

            $described['bound_by'] = $described['bound_by'] === 'elementor conditions'
                ? 'elementor conditions + template type'
                : 'template type';
        } elseif (in_array($templateType, self::ELEMENTOR_REUSABLE, true)) {
            $described['bound_by'] = 'elementor ' . $templateType . ' template (inserted by hand)';
        }

        $described['applies_to'] = array_values(array_unique($described['applies_to']));

        return $described;
    }

}
