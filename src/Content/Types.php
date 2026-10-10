<?php
declare(strict_types=1);

namespace Turgor\LMS\Content;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Which post types this site keeps its courses, lessons, topics and quizzes in.
 *
 * TWO NAMING SCHEMES, DECIDED ONCE PER SITE
 *
 * A site moving off LearnDash already has its content as `sfwd-courses`,
 * `sfwd-lessons`, `sfwd-topic` and `sfwd-quiz` posts, with permalinks, menus
 * and app URLs pointing at them, so it keeps those names. Every other site -
 * which is almost every site installing from WordPress.org - gets this
 * plugin's own `turgee_course`, `turgee_lesson`, `turgee_topic` and
 * `turgee_quiz`: a plugin registers names under its own prefix, and taking
 * LearnDash's would also hand those posts to LearnDash if it were ever
 * installed alongside.
 *
 * Everything that needs a post type asks here rather than naming one, so the
 * rest of the plugin has a single code path for both kinds of site.
 *
 * The choice is stored the first time it is made and never changes on its
 * own. A site that started on the default types under 0.3.7, when they were
 * the LearnDash names, has its posts moved to the plugin's own names once.
 */
final class Types
{
    public const OPTION = 'turgee_post_type_names';

    public const OWN       = 'own';
    public const LEARNDASH = 'learndash';

    /** @var array<string, string> */
    public const LEARNDASH_NAMES = [
        'course' => 'sfwd-courses',
        'lesson' => 'sfwd-lessons',
        'topic'  => 'sfwd-topic',
        'quiz'   => 'sfwd-quiz',
    ];

    /** @var array<string, string> */
    public const OWN_NAMES = [
        'course' => 'turgee_course',
        'lesson' => 'turgee_lesson',
        'topic'  => 'turgee_topic',
        'quiz'   => 'turgee_quiz',
    ];

    private static ?string $scheme = null;

    public static function course(): string
    {
        return self::names()['course'];
    }

    public static function lesson(): string
    {
        return self::names()['lesson'];
    }

    public static function topic(): string
    {
        return self::names()['topic'];
    }

    public static function quiz(): string
    {
        return self::names()['quiz'];
    }

    /**
     * The lesson and topic types - the steps a student reads.
     *
     * @return list<string>
     */
    public static function steps(): array
    {
        return [self::lesson(), self::topic()];
    }

    /**
     * Course, lesson, topic and quiz, in that order.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return array_values(self::names());
    }

    /**
     * kind => post type for this site: course, lesson, topic, quiz.
     *
     * @return array<string, string>
     */
    public static function names(): array
    {
        return self::scheme() === self::OWN ? self::OWN_NAMES : self::LEARNDASH_NAMES;
    }

    /** 'course', 'lesson', 'topic', 'quiz', or null for any other post type. */
    public static function kindOf(string $postType): ?string
    {
        $kind = array_search($postType, self::names(), true);

        return is_string($kind) ? $kind : null;
    }

    public static function scheme(): string
    {
        if (self::$scheme !== null) {
            return self::$scheme;
        }

        $stored = get_option(self::OPTION);

        if ($stored === self::OWN || $stored === self::LEARNDASH) {
            return self::$scheme = $stored;
        }

        // Before every plugin has loaded, LearnDash's own constant may not be
        // defined yet - answer for now, but decide (and store) only once it
        // is safe to.
        if (! did_action('plugins_loaded')) {
            return self::detect();
        }

        return self::$scheme = self::decide();
    }

    /** Forgets the cached answer; for tests and after decide(). */
    public static function reset(): void
    {
        self::$scheme = null;
    }

    /**
     * Makes and stores the choice. Called once per site.
     */
    public static function decide(): string
    {
        $scheme = self::detect();

        if ($scheme === self::OWN && get_option(PostTypes::DEFAULTS_OPTION) === 'yes') {
            self::moveToOwnNames();
        }

        update_option(self::OPTION, $scheme, true);
        self::$scheme = $scheme;

        return $scheme;
    }

    private static function detect(): string
    {
        // A site that started on the default types (0.3.7) has no LearnDash
        // history, only LearnDash-named posts this plugin created itself.
        if (get_option(PostTypes::DEFAULTS_OPTION) === 'yes' && ! defined('LEARNDASH_VERSION')) {
            return self::OWN;
        }

        if (defined('LEARNDASH_VERSION') || get_option(PostTypes::DEFAULTS_OPTION) === 'no' || PostTypes::snapshot() !== []) {
            return self::LEARNDASH;
        }

        return self::hasPostsOf(self::LEARNDASH_NAMES) ? self::LEARNDASH : self::OWN;
    }

    /**
     * @param array<string, string> $names
     */
    private static function hasPostsOf(array $names): bool
    {
        global $wpdb;

        $types = array_values($names);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-time decision, stored in an option straight after
        return $wpdb->get_var($wpdb->prepare(
            'SELECT 1 FROM %i WHERE post_type IN (%s, %s, %s, %s) LIMIT 1',
            $wpdb->posts,
            $types[0],
            $types[1],
            $types[2],
            $types[3]
        )) !== null;
    }

    /**
     * Moves posts this plugin created under the LearnDash names (0.3.7's
     * default types) to its own names. Menu items pointing at a course
     * archive or post move with them. The URLs do not change: the rewrite
     * slugs (/courses/, /lessons/, /topic/, /quizzes/) are the same.
     */
    private static function moveToOwnNames(): void
    {
        global $wpdb;

        foreach (self::LEARNDASH_NAMES as $kind => $old) {
            $new = self::OWN_NAMES[$kind];

            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- a one-time migration; the object cache is flushed below
            $wpdb->update($wpdb->posts, ['post_type' => $new], ['post_type' => $old]);
            $wpdb->update($wpdb->postmeta, ['meta_value' => $new], ['meta_key' => '_menu_item_object', 'meta_value' => $old]);
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
        }

        wp_cache_flush();
    }
}
