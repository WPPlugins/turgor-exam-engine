<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Where this site keeps LearnDash's quiz tables.
 *
 * TWO NAMING SCHEMES, AND NEITHER IS SAFE TO ASSUME
 *
 * LearnDash's quiz engine is WpProQuiz, absorbed years ago. It arrived using
 * `{prefix}wp_pro_quiz_*` and was later renamed to
 * `{prefix}learndash_pro_quiz_*`. Both are in the wild: the rename ran as an
 * upgrade routine, and an install that has never completed it - or was
 * restored from an older backup, or copied between environments mid-upgrade -
 * still answers to the old names.
 *
 * Every importer here hardcoded the new one. On a site with the old names the
 * failure is quiet and total: SHOW TABLES matches nothing, the importer
 * reports "does not exist - nothing to import", and somebody concludes their
 * quizzes did not survive the migration. The site this was built against
 * happens to use the new names, so nothing ever caught it.
 *
 * THIS PROGRAMME HAS ALREADY BEEN WRONG ABOUT THESE EXACT TABLE NAMES ONCE
 *
 * `wp_pro_quiz_` was one of four things guessed rather than measured, along
 * with `_ld_price_type`, the course_join condition, and the assumption that
 * every question had a post. Each guess was plausible and each reported
 * success while being wrong. So this asks the database instead of choosing.
 *
 * RESOLVED ONCE PER REQUEST, not cached in an option: an option would have to
 * be invalidated when somebody finally runs the upgrade, and getting that
 * wrong points the importer at a table that no longer exists. Two SHOW TABLES
 * queries on an admin screen is not a cost worth being clever about.
 */
final class LearnDashTables
{
    /**
     * Suffixes, in the order they are tried.
     *
     * The modern name first, because almost every live site is on it and the
     * first probe is then the only one.
     */
    public const SCHEMES = ['learndash_pro_quiz_', 'wp_pro_quiz_'];

    /** @var array<string, string> */
    private static array $resolved = [];

    /**
     * The full table name for a ProQuiz table, e.g. 'master' or 'question'.
     *
     * Returns the modern name when NEITHER exists, so callers that go on to
     * probe with tableExists() get a sensible name to report, and the error
     * somebody reads names the table they were expecting.
     */
    public static function table(string $name): string
    {
        global $wpdb;

        if (isset(self::$resolved[$name])) {
            return self::$resolved[$name];
        }

        $found = $wpdb->prefix . self::SCHEMES[0] . $name;

        foreach (self::SCHEMES as $scheme) {
            $candidate = $wpdb->prefix . $scheme . $name;

            if (self::exists($candidate)) {
                $found = $candidate;
                break;
            }
        }

        self::$resolved[$name] = $found;

        return $found;
    }

    public static function master(): string
    {
        return self::table('master');
    }

    public static function question(): string
    {
        return self::table('question');
    }

    public static function category(): string
    {
        return self::table('category');
    }

    public static function statistic(): string
    {
        return self::table('statistic');
    }

    public static function statisticRef(): string
    {
        return self::table('statistic_ref');
    }

    /**
     * Which scheme this site actually uses, for reporting.
     *
     * Returns '' when no ProQuiz table exists at all - a site that never had
     * LearnDash, or one where it has been deleted rather than deactivated.
     */
    public static function scheme(): string
    {
        global $wpdb;

        // PROBES MORE THAN ONE TABLE. An earlier version asked only about
        // `master`, which made scheme() and table() able to disagree: table()
        // resolves each name independently, so a site missing that one table -
        // a partial restore, a botched rename, a half-finished upgrade - had
        // its questions found while the report said "none found". The two
        // answers have to come from the same evidence.
        foreach (self::SCHEMES as $scheme) {
            foreach (['master', 'question'] as $name) {
                if (self::exists($wpdb->prefix . $scheme . $name)) {
                    return $scheme;
                }
            }
        }

        return '';
    }

    public static function exists(string $table): bool
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== null;
    }

    /**
     * Every LearnDash question category's own id and name, read directly -
     * shared by QuizImporter (which turns a quiz's categories into
     * sections/topics) and QuestionImporter (which resolves a question's
     * raw category_id to a name before handing it to
     * QuestionCategoryWriter::getOrCreate() - see that class for why a name,
     * not LearnDash's own numbering, is what this plugin keeps).
     *
     * @return array<int, string> category_id => category_name
     */
    public static function categoryNames(): array
    {
        global $wpdb;

        $table = self::category();

        if (! self::exists($table)) {
            return [];
        }

        $names = [];

        foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT category_id, category_name FROM %i", $table)) as $row) {
            $names[(int) $row->category_id] = (string) $row->category_name;
        }

        return $names;
    }

    /**
     * Forgets what was resolved.
     *
     * For tests, which create and drop these tables between cases - and for
     * the one real situation that matters, a site that runs LearnDash's
     * rename while this plugin is loaded.
     */
    public static function forget(): void
    {
        self::$resolved = [];
    }
}
