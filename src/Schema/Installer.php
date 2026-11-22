<?php
declare(strict_types=1);

namespace Turgor\LMS\Schema;

if (! defined('ABSPATH')) {
    exit;
}

final class Installer
{
    /**
     * 1.10.0 adds turgee_attempt_answers.filled - typed answers, for
     * fill-in-the-blank questions.
     *
     * A COLUMN OF ITS OWN rather than sharing `selected`, which holds answer
     * POSITIONS and is read back through array_map('intval'). A student who
     * typed "3" into a gap would survive that intact and one who typed "water"
     * would come back as 0 - and nothing would report an error, because 0 is a
     * perfectly good position. Two kinds of answer, two columns, and no code
     * anywhere has to guess which kind it is holding.
     *
     * 1.11.0 adds turgee_products, turgee_product_items and turgee_entitlements -
     * sub-project #7. turgee_products carries ld_group_id and ld_bundle_course_id,
     * neither of which is in the original design: the same course is already
     * sold, informally, as a LearnDash `groups` post (StorefrontReader) or a
     * course post nesting others in ld_course_steps (CourseReader), and an
     * importer for either needs the same kind of idempotency key
     * ld_question_id and ld_pro_quiz_id already are.
     *
     * 1.12.0 adds turgee_entitlements.grant_idempotency, UNIQUE on
     * (user_id, source, source_ref, course_id). EntitlementGrant::grant()
     * must survive a retried webhook without double-granting. user_id is IN
     * the key deliberately, not an afterthought: GroupAccessImporter writes
     * the SAME source_ref ('ld:group:<id>') for every member of a group, so a
     * key without user_id would let the second migrated student's entitlement
     * collide with the first's and silently vanish.
     *
     * 1.13.0 makes turgee_products.product_post_id UNIQUE (was a plain KEY).
     * Reading the real `learndash-woocommerce` plugin source (Task 11
     * investigation) for how it maps a WooCommerce product to courses -
     * `_related_course`/`_related_group` postmeta on the product post -
     * found that an importer for it needs the exact idempotency key
     * ld_group_id and ld_bundle_course_id already are, and product_post_id
     * was left a plain KEY when the design first anticipated the column,
     * before any importer existed to rely on it. dbDelta cannot widen a
     * KEY to UNIQUE on a table that already exists - the identical blind
     * spot migrateNullability() exists to work around for a NULL
     * relaxation - so this needs the same kind of explicit migration step.
     *
     * 1.14.0 adds turgee_products.play_product_id - a Google Play SKU, the
     * third product origin alongside ld_group_id/ld_bundle_course_id/
     * product_post_id. Task 10's live vulnerability fix needs course
     * access to be DERIVED from the verified Play product ID, never
     * trusted from the request - and per the site owner directly ("why to hardcode
     * php code, more courses/products will be added later"), that mapping
     * belongs in this table as data, the same way a WooCommerce or
     * LearnDash-group origin does, not as a PHP array literal that needs a
     * deploy every time a new course is added to the Play Store. Nullable
     * and UNIQUE, same idempotency-key reasoning as the other three origin
     * columns.
     *
     * 1.15.0 adds turgee_quizzes.uses_default_time_limit,
     * uses_default_passing_percent, uses_default_max_attempts and
     * uses_default_questions_per_page - the quiz-settings global-default/
     * per-quiz-override feature (the site owner: "i want... simplified and global
     * settings for quiz with option to overwrite individual quiz
     * setting"). NOT a reinterpretation of NULL on the four columns these
     * flags pair with: time_limit/passing_percent/max_attempts already mean
     * something specific when NULL (untimed, always-passes, unlimited
     * retakes) for every quiz imported so far, and overloading NULL a
     * second time to also mean "inherit the site default" would silently
     * change every existing quiz's behaviour the moment a default is ever
     * set. Each flag defaults to 0 - "use my own stored value, exactly as
     * imported" - so shipping this is a no-op until an editor explicitly
     * opts a quiz in. See the quiz settings design notes.
     *
     * 1.16.0 adds turgee_lesson_samples - free-preview lessons (the site owner: "course/
     * lessons should have option to make it sample with option to make it
     * view without login and enroll or after login and enroll"). A NEW
     * TABLE, not columns on turgee_course_structure: the course builder's own
     * docblock warns that re-running the LearnDash import replaces a
     * course's structure wholesale, and an admin-set flag living on that
     * table would be silently wiped the next time somebody re-imports.
     * Keyed on (course_id, lesson_id) rather than lesson_id alone because a
     * lesson shared between two courses (CourseAccess's own long-standing
     * concern - see courseIdsForStep()) may legitimately be a free sample
     * in one and paid content in the other. requires_login distinguishes
     * "anyone, logged out included" from "signed in, but not enrolled or
     * purchased" - the two modes asked for. No row for a (course, lesson)
     * pair means "not a sample", the same fail-closed default every other
     * access table in this schema uses.
     *
     * 1.17.0 adds turgee_question_categories and turgee_questions.difficulty (the site owner:
     * "add categories and types to quiz questions so that quiz questions
     * can be classified into easy/hard and question category"). See the
     * comments directly above the two CREATE TABLE statements for why
     * category_id changes MEANING as well as gaining a table to point at -
     * it stops being LearnDash's own numbering and becomes this plugin's.
     *
     * 1.18.0 adds turgee_time_log - lesson/topic time tracking (the site owner asked for
     * "time tracking per quiz and question, lesson, courses" while
     * reviewing Uncanny's Pro "Simple Course Timer"). Quiz time already had
     * a home: turgee_attempts.time_spent_seconds, captured since schema 1.8.0.
     * Lesson and topic time had none - nothing on a read-only page ever
     * told the server a student was there - so this is new capture, not a
     * new column on an old table: one row per (user, step), accumulated by
     * a heartbeat rather than measured start-to-finish, because a tab left
     * open overnight is not eighteen hours of study. Per-QUESTION time
     * (the fourth granularity asked for) is deliberately NOT in this
     * release - it would mean changing what the live quiz-answer-submission
     * request carries, and every past change to that contract has needed
     * its own dedicated pass (see QuizAttempt's and turgee_attempt_answers' own
     * history in this file). Bundling it into a lesson-timer release would
     * be exactly the kind of rushed, unscoped change this project has spent
     * multiple sessions recovering from elsewhere.
     */
    /**
     * 1.19.0 adds turgee_products.billing_type ('one_time' | 'subscription' |
     * 'free'). Every product built before this - LearnDash groups/bundles,
     * WooCommerce and Play imports - is a one-time purchase, so DEFAULT
     * 'one_time' is what every existing row is, not a guess.
     *
     * This is a NEW column on an existing table, which dbDelta handles on
     * its own (unlike the nullability and uniqueness changes documented in
     * migrateNullability()/migrateProductPostUniqueness() above - those are
     * the two comparisons dbDelta does not make; adding a column outright is
     * the case it was built for).
     *
     * The admin-facing Products screen (ProductBuilder/ProductsPage) is the
     * first writer that actually sets this to anything but the default -
     * the site owner: "did we set option to make courses open/free but enrolment
     * required/paid once/subscription and adding courses to group and
     * follow same enrol path for group like courses."
     */
    /**
     * 1.20.0 adds turgee_ratings and turgee_content_reports - the two halves of
     * "students tell us something about the content" (the site owner: "make a rating
     * system for course/product. lesson report, quiz questions report in
     * quiz review page to admin with comment what is error").
     *
     * TWO TABLES, NOT ONE, and the temptation to merge them is real: both
     * are a row saying (this student, this piece of content, this text).
     * They diverge on everything that matters afterwards. A rating is one
     * per student per subject, replaced in place, read as an AVERAGE by
     * every visitor to a course page. A report is many per student, never
     * replaced, read one at a time by an editor, and carries a workflow -
     * who closed it, when, and what they did. A single table would need a
     * nullable score, a nullable status pair, a UNIQUE key that applies to
     * half its rows, and an index for two access patterns that share
     * nothing. See the comments above each CREATE TABLE below.
     *
     * BOTH ARE NEW TABLES, which dbDelta creates outright - neither of the
     * two comparisons dbDelta cannot make (nullability, index uniqueness -
     * see migrateNullability() and migrateProductPostUniqueness()) is in
     * play here.
     */
    /**
     * 1.21.0 adds turgee_products.access_starts_at/access_ends_at and
     * turgee_entitlements.starts_at - a fixed calendar window as an alternative
     * to access_days, for a product where every buyer's access should end
     * (and, if set, begin) on the SAME date regardless of when they bought -
     * an exam-cycle course sold on a rolling basis, say, rather than one
     * priced by how long each student gets it for.
     *
     * AN ALTERNATIVE MODE, NOT A REPLACEMENT. access_days keeps meaning
     * exactly what it always has - "days from THIS purchase" - and every
     * product ever saved has these two columns NULL, so
     * EntitlementGrant::grant() falls through to the exact access_days
     * logic it already had. Nothing about an existing product's behaviour
     * changes by this column existing.
     *
     * access_starts_at GATES ACCESS, IT IS NOT A DISPLAY DATE. A student who
     * buys before it is still granted the entitlement now - the record that
     * they bought is immediate - but Access\Entitlements::liveCourseIds()
     * does not count the grant as LIVE until that date arrives, the same
     * way an already-past access_ends_at already stops counting one as live.
     * Confirmed directly (the site owner): "gates access... course stays locked
     * until that date".
     *
     * THREE NEW COLUMNS, ALL NULLABLE, WHICH IS THE CASE dbDelta ADDS ON ITS
     * OWN - same reasoning 1.19.0's own comment gives for billing_type.
     */
    /**
     * 1.22.0 adds turgee_questions.topic and turgee_questions.subtopic - a finer split
     * than category_id for classifying a question, imported from the Quiz
     * Toolkit's spreadsheet columns of the same name.
     *
     * TWO NEW NULLABLE COLUMNS, WHICH dbDelta ADDS ON ITS OWN, same as
     * billing_type (1.19.0) and the 1.21.0 columns above - no migration step
     * needed beyond the CREATE TABLE statement gaining them.
     *
     * THE VERSION BUMP IS THE WHOLE POINT. Adding columns to the SQL below
     * without bumping this constant is invisible to every site already
     * running an earlier version: maybeInstall() (see turgor-exam-engine.php) skips
     * install() entirely once the stored option already equals
     * SCHEMA_VERSION, so dbDelta never runs and the columns never get
     * created - exactly what happened here, and why importing a question
     * with a topic/subtopic failed with an "Unknown column" error on a site
     * that already had schema 1.21.0 installed.
     */
    /*
     * 1.33.0 adds turgee_assignment_submissions: a student's written answer to
     * an assignment step, and the mark and feedback it received. One row per
     * student per step. A new table, so nothing existing changes. See
     * Write\Assignments.
     */
    /*
     * 1.32.0 adds turgee_passages (a reading text several questions share)
     * and turgee_questions.passage_id, nullable, so every existing question is
     * unchanged. See Write\QuestionPassage.
     */
    /*
     * 1.31.0 adds turgee_quiz_pools: a section that draws N random questions
     * from one category instead of holding placed ones. A new table, so nothing
     * existing changes. See Write\QuizPool.
     */
    /*
     * 1.30.0 adds turgee_quizzes.opens_at and closes_at: the window a quiz is
     * open in (UTC, nullable). NULL means no limit at that end, so every existing
     * quiz is unchanged. See Write\QuizWindow.
     */
    /*
     * 1.24.0 adds turgee_quizzes.open_to_all: a quiz any signed-in student
     * may sit without a course or an enrolment - a standalone mock test.
     * A new NOT NULL DEFAULT 0 column, which dbDelta adds on its own; every
     * existing quiz reads 0 and keeps its course-only access.
     */
    /*
     * 1.25.0, for exam papers:
     *
     * - turgee_questions.negative_points becomes NULLABLE, and NULL is what
     *   "not set" now means. A question's own value wins over its quiz's
     *   (or exam topic's) rate when it is set, INCLUDING an explicit 0 -
     *   which is how one GATE section holds MCQs that cost 1/3 alongside
     *   MSQ and NAT questions that cost nothing. Under NOT NULL DEFAULT 0
     *   "0" had to mean "use the rate", so every existing 0 is turned into
     *   NULL once, on the upgrade (see migrateUnsetPenalties()); nothing
     *   that was marked before is marked differently after.
     * - points, negative_points and answer points widen to four decimal
     *   places: 30/35 = 0.8571 and a penalty of 0.2143 (IBPS Quant) were
     *   being stored as 0.86 and 0.21, which over 35 questions is a
     *   visibly wrong total.
     * - partial_marking: per question, opt-in. A multiple-answer question
     *   with it on earns a share of its marks for a partly right selection
     *   with no wrong option in it, JEE Advanced style. Off for every
     *   existing question.
     * - text_alt, explanation_alt and answer text_alt: a second-language
     *   version (for example Hindi) of the question, shown when a student
     *   switches language in Exam Mode. NULL = no translation.
     * - 1.26.0: turgee_course_structure.group_id - the topic (a heading
     *   that groups lessons inside a section) a lesson or course-level quiz
     *   sits in. NULL = not in a topic. Topic rows themselves are
     *   item_type 'group', titled from turgee_sections like a section.
     */
    /**
     * 1.27.0 adds turgee_lesson_videos - a lesson's or topic's concept video:
     * where it is, its poster, its length and its named chapters, set in the
     * "Lesson video" box on the lesson editor and returned by
     * turgee/v1/lessons/{id} to a student who can read the lesson.
     *
     * A TABLE OF ITS OWN, for the reason turgee_lesson_samples has one: src/
     * never writes post meta (NoPostMutationFunctionsTest), and a LearnDash
     * re-import replaces the structure tables wholesale. Keyed on the step
     * and the video's number - a lesson can have several, one per subtopic,
     * each placed in the text with [turgee_video n="2"]. Not on the course:
     * unlike a free sample, a video is the lesson's own content and is the
     * same in every course the lesson sits in.
     *
     * A NEW TABLE, WHICH dbDelta CREATES ON ITS OWN once the version below
     * moves.
     *
     * 1.28.0 adds turgee_play_purchase_log - a visible "did this unlock"
     * record for every Google Play unlock attempt, not only the ones that
     * succeeded. Before this, a purchase UnlockCourse::handle() could not
     * verify, or verified for a product with nothing configured yet, left
     * NO row anywhere - turgee_entitlements only ever gets a row once a
     * grant actually succeeds - so a paying customer stuck mid-purchase
     * was invisible to any admin screen; the only way to find them was a
     * support report plus a manual PHP error_log read. One row per
     * (user_id, purchase_token), updated in place on every retry rather
     * than appended, so a flaky connection that calls Unlock Course five
     * times for the same purchase leaves one row with the latest status,
     * not five. status is 'granted' | 'pending' | 'refunded' | 'failed' -
     * the same four outcomes UnlockCourse::handle() already produces,
     * named instead of left as an HTTP code nothing stores.
     *
     * 1.29.0 adds turgee_quiz_attempts.excluded_from_limit - a NOT NULL
     * DEFAULT 0 column, which dbDelta adds on its own. An admin resetting a
     * student's retakes (Admin\Results) sets it on that student's finished
     * attempts, so they stop counting against the quiz's retake limit while
     * their scores stay on record. Deleting the attempts instead would have
     * thrown away the very history a teacher looks at before deciding.
     *
     * Also 1.29.0: turgee_question_answers.match_text, nullable - the partner
     * a matching (matrix_sort_answer) question pairs each item with.
     * WpProQuiz kept it as `_sortString`; it was not imported before, so a
     * matching question needs the question import run again to get it.
     *
     * 1.34.0 adds turgee_questions.created_by, nullable: who wrote a question
     * made in the editor. NULL (every imported question) means only someone
     * who may edit other people's posts can change it - see
     * QuestionWriter::canEdit().
     *
     * 1.34.0 also adds turgee_quizzes.review_policy, nullable: when a student
     * may see the marked paper with the answers (Write\ReviewPolicy). NULL
     * follows the site default.
     *
     * 1.35.0 adds turgee_lesson_videos.attachment_id, nullable: the media
     * library file a video was chosen from. `source` still holds its full
     * URL (other plugins read that column), but the lesson asks the media
     * library for the file's current address, so a change of domain or a
     * move to https does not break the video - see LessonVideoReader::stored().
     *
     * 1.36.0 adds turgee_questions.updated_at, nullable: when a question was
     * last saved by QuestionWriter. Question Studio sends back the value it
     * loaded, and a save is refused when it no longer matches - somebody
     * else saved in between. NULL (every imported or never-edited question)
     * is a version like any other. dbDelta adds a nullable column on its
     * own; the bump is what makes it run.
     */
    public const SCHEMA_VERSION = '1.36.0';
    public const VERSION_OPTION = 'turgee_lms_schema_version';

    public static function install(): void
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $collate = $wpdb->get_charset_collate();

        // Read before anything below overwrites it - the one-time data
        // migrations at the end only run for a site coming from before them.
        $previous = get_option(self::VERSION_OPTION);

        // FIRST OF ALL, before even the index fix below: a site that ran
        // this plugin under its previous name (LessonBasket LMS, prefix
        // lb_) needs its tables and options moved to their new tg_ names
        // before anything else touches them - see BrandMigration's own
        // docblock. A fresh install, or one already migrated, is a no-op.
        BrandMigration::run();

        // Runs BEFORE dbDelta, not after: dbDelta issues a blind ADD for an
        // index whose uniqueness changed rather than dropping the old one
        // first, and two indexes cannot share a name in MySQL/MariaDB - so
        // running this first fixes an old table's index before dbDelta ever
        // compares against it, instead of racing dbDelta into a "Duplicate
        // key name" error it would otherwise throw on every plugins_loaded
        // until this had already run once.
        self::migrateProductPostUniqueness();

        foreach (self::statements($collate) as $sql) {
            dbDelta($sql);
        }

        self::migrateNullability();

        if (is_string($previous) && version_compare($previous, '1.25.0', '<')) {
            self::migrateUnsetPenalties();
        }

        // 1.23.0: earlier builds checked turgorlabs.com for updates on a
        // daily cron. Updates now come from WordPress.org only, so drop the
        // leftover schedule and its cached response.
        wp_clear_scheduled_hook('tg_lms_update_check');
        delete_option('turgee_lms_update_info');

        update_option(self::VERSION_OPTION, self::SCHEMA_VERSION);
    }

    /**
     * Applies nullability changes that dbDelta cannot.
     *
     * dbDelta compares a column's Type and its DEFAULT, and nothing else - it
     * never looks at Null. WordPress's own source confirms this: the only
     * comparisons in the column loop are `$tablefield->Type !== $fieldtype`
     * and a DEFAULT regex. So relaxing NOT NULL to NULL on a table that
     * already exists produces no ALTER at all, silently.
     *
     * That is invisible to a test suite which drops and recreates its tables,
     * which is what this one did. It surfaced on a live site as
     * "Column 'question_post_id' cannot be null" during a question import that
     * had already migrated 26,790 rows.
     *
     * Each entry is checked before it is altered, so this costs one SHOW
     * COLUMNS per column per activation and does nothing on a correct schema.
     */
    private static function migrateNullability(): void
    {
        global $wpdb;

        $relaxed = [
            [Tables::questions(), 'question_post_id', 'bigint(20) unsigned NULL'],
            [Tables::quizzes(), 'quiz_post_id', 'bigint(20) unsigned NULL'],
            [Tables::questions(), 'negative_points', 'decimal(10,4) NULL DEFAULT NULL'],
        ];

        foreach ($relaxed as [$table, $column, $definition]) {
            $current = $wpdb->get_row($wpdb->prepare(
                'SHOW COLUMNS FROM %i LIKE %s',
                $table,
                $column
            ));

            // Absent means the table was just created correctly, or does not
            // exist yet; either way there is nothing to relax.
            if ($current === null || $current->Null === 'YES') {
                continue;
            }

            // $definition is a column type from the fixed $relaxed list above
            // (e.g. 'bigint(20) unsigned NULL'); a type cannot be a placeholder.
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- every value is passed through $wpdb->prepare(); only placeholders and table names are built in code
            $wpdb->query($wpdb->prepare("ALTER TABLE %i MODIFY %i {$definition}", $table, $column));
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        }
    }

    /**
     * Before 1.25.0 a question's negative_points of 0 meant "not set - use
     * the quiz's rate", because the column could not hold anything else.
     * From 1.25.0 a set 0 means "this question costs nothing", so the old
     * zeros become NULL, once, keeping every existing paper marked exactly
     * as it was.
     */
    private static function migrateUnsetPenalties(): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare('UPDATE %i SET negative_points = NULL WHERE negative_points = 0', Tables::questions()));
    }

    /**
     * Widens turgee_products.product_post_id's plain KEY to UNIQUE (schema
     * 1.13.0), for a table that already exists.
     *
     * dbDelta diffs a table's columns, never its indexes' uniqueness - the
     * same limitation migrateNullability() documents for NULL. A table
     * created before 1.13.0 keeps its non-unique `product_post` key
     * forever unless something drops and re-adds it explicitly, which is
     * exactly what would let WooProductImporter's upsert-by-product_post_id
     * silently duplicate a row on a second run instead of updating it.
     */
    private static function migrateProductPostUniqueness(): void
    {
        global $wpdb;

        $table = Tables::products();

        // A first activation runs this before dbDelta() has created the
        // table; asking a missing table for its indexes logs a database
        // error, so check it exists first.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === null) {
            return;
        }

        $index = $wpdb->get_row($wpdb->prepare("SHOW INDEX FROM %i WHERE Key_name = 'product_post'", $table));

        // Absent means the table was just created correctly (already
        // UNIQUE via dbDelta), or does not exist yet; either way there is
        // nothing to widen.
        if ($index === null || (int) $index->Non_unique === 0) {
            return;
        }

        $wpdb->query($wpdb->prepare("ALTER TABLE %i DROP INDEX product_post", $table));
        $wpdb->query($wpdb->prepare("ALTER TABLE %i ADD UNIQUE KEY product_post (product_post_id)", $table));
    }

    /** @return string[] */
    private static function statements(string $collate): array
    {
        return [
            'CREATE TABLE ' . Tables::sections() . " (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                course_id bigint(20) unsigned NOT NULL,
                ld_section_id bigint(20) unsigned NULL,
                title varchar(255) NOT NULL,
                description text NULL,
                PRIMARY KEY  (id),
                KEY course (course_id),
                KEY ld_section (course_id, ld_section_id)
            ) ENGINE=InnoDB {$collate};",

            'CREATE TABLE ' . Tables::courseStructure() . " (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                course_id bigint(20) unsigned NOT NULL,
                section_id bigint(20) unsigned NULL,
                group_id bigint(20) unsigned NULL,
                item_type varchar(16) NOT NULL,
                item_id bigint(20) unsigned NOT NULL,
                position int(10) unsigned NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY course_item (course_id, item_type, item_id),
                KEY course_order (course_id, section_id, position)
            ) ENGINE=InnoDB {$collate};",

            // parent_id is the step this row hangs DIRECTLY from: the lesson
            // for a topic or a lesson-level quiz, and the TOPIC for a quiz
            // nested under one.
            //
            // Without it this table cannot answer "which quizzes belong to
            // topic T", because every row is keyed on the lesson at the top of
            // the branch. That looked harmless - progress counting, which is
            // what the table was built for, only needs the course-scoped set -
            // right up until the app asked the question: LessonViewModel
            // flattens lessons and topics into one navigable sequence and
            // requests quizzes for whichever step the student is on, topic IDs
            // included. Answering that from lesson_id returns nothing.
            //
            // Existing rows carry 0 until the structure import is re-run, and
            // the coverage report says so rather than letting 0 read as a
            // lesson-level quiz.
            'CREATE TABLE ' . Tables::lessonStructure() . " (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                lesson_id bigint(20) unsigned NOT NULL,
                parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
                item_type varchar(16) NOT NULL,
                item_id bigint(20) unsigned NOT NULL,
                position int(10) unsigned NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY lesson_item (lesson_id, item_type, item_id),
                KEY lesson_order (lesson_id, position),
                KEY parent_order (parent_id, item_type, position)
            ) ENGINE=InnoDB {$collate};",

            // `source` exists so the importer can prune. It deletes rows it
            // owns (source = 'import') that LearnDash no longer has, and must
            // never touch progress the app itself recorded once students are
            // on the new player. The DEFAULT is deliberately 'native', not
            // 'import': a future writer that forgets to set the column
            // produces rows the importer will REFUSE to delete. Getting it
            // wrong that way costs a stale row; the other default would cost
            // a student's real progress.
            'CREATE TABLE ' . Tables::progress() . " (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                user_id bigint(20) unsigned NOT NULL,
                course_id bigint(20) unsigned NOT NULL,
                step_id bigint(20) unsigned NOT NULL,
                step_type varchar(16) NOT NULL,
                status varchar(16) NOT NULL,
                completed_at datetime NULL,
                source varchar(32) NOT NULL DEFAULT 'native',
                PRIMARY KEY  (id),
                UNIQUE KEY user_course_step (user_id, course_id, step_id, step_type),
                KEY course_progress (user_id, course_id, status),
                KEY course_source (course_id, source)
            ) ENGINE=InnoDB {$collate};",

            'CREATE TABLE ' . Tables::enrollment() . " (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                user_id bigint(20) unsigned NOT NULL,
                course_id bigint(20) unsigned NOT NULL,
                source varchar(32) NOT NULL,
                source_ref varchar(64) NULL,
                started_at datetime NOT NULL,
                expires_at datetime NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY user_course (user_id, course_id),
                KEY course (course_id),
                KEY expiry (expires_at)
            ) ENGINE=InnoDB {$collate};",

            'CREATE TABLE ' . Tables::progressCache() . " (
                user_id bigint(20) unsigned NOT NULL,
                course_id bigint(20) unsigned NOT NULL,
                total_steps int(10) unsigned NOT NULL DEFAULT 0,
                completed_steps int(10) unsigned NOT NULL DEFAULT 0,
                total_lessons int(10) unsigned NOT NULL DEFAULT 0,
                completed_lessons int(10) unsigned NOT NULL DEFAULT 0,
                percent tinyint(3) unsigned NOT NULL DEFAULT 0,
                last_step_id bigint(20) unsigned NULL,
                last_accessed_at datetime NULL,
                PRIMARY KEY  (user_id, course_id)
            ) ENGINE=InnoDB {$collate};",

            // Whether a course can be entered without an enrollment row.
            //
            // LearnDash answers this with three separate conditions inside
            // sfwd_lms_has_access_fn(), not one flag, so it cannot be read off
            // a single meta key at request time without repeating that logic
            // in every endpoint. Resolving it once, here, is what lets
            // CourseAccess be the only place the question is asked.
            //
            // open_reason records WHICH condition decided it. Without it a
            // wrong projection is a bare boolean that can only be disbelieved,
            // not interrogated - and this table controls whether paid content
            // is handed out for free, so 'why' has to survive the write.
            'CREATE TABLE ' . Tables::courseAccess() . " (
                course_id bigint(20) unsigned NOT NULL,
                access_mode varchar(16) NOT NULL DEFAULT 'restricted',
                price_type varchar(32) NOT NULL DEFAULT '',
                open_reason varchar(32) NOT NULL DEFAULT '',
                source varchar(32) NOT NULL DEFAULT 'native',
                updated_at datetime NOT NULL,
                PRIMARY KEY  (course_id),
                KEY mode (access_mode)
            ) ENGINE=InnoDB {$collate};",

            // Free-preview lessons, schema 1.16.0. A separate table from
            // turgee_course_structure on purpose - see the schema docblock for
            // why an admin-set flag cannot safely live on a table the
            // LearnDash import replaces wholesale. No row for a
            // (course_id, lesson_id) pair means "not a sample".
            'CREATE TABLE ' . Tables::lessonSamples() . " (
                id             bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                course_id      bigint(20) unsigned NOT NULL,
                lesson_id      bigint(20) unsigned NOT NULL,
                requires_login tinyint(1) NOT NULL DEFAULT 0,
                PRIMARY KEY  (id),
                UNIQUE KEY course_lesson (course_id, lesson_id),
                KEY lesson (lesson_id)
            ) ENGINE=InnoDB {$collate};",

            // ---------------------------------------------------------------
            // Quiz engine, schema 1.4.0.
            //
            // 27,035 questions against 145 total attempts: the bank is the
            // asset and the attempt history is rounding error. The keys below
            // are chosen accordingly - they protect the bank from duplication
            // on re-import, which no row count would reveal.
            // ---------------------------------------------------------------

            // Identity is the pro_quiz_master row, not the sfwd-quiz post -
            // the same lesson turgee_questions learned the expensive way. There
            // are 462 masters against 373 quiz posts, so keying on the post
            // would silently drop 89 quizzes.
            'CREATE TABLE ' . Tables::quizzes() . " (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                quiz_post_id bigint(20) unsigned NULL,
                time_limit int(10) unsigned NULL,
                negative_marking tinyint(1) NOT NULL DEFAULT 0,
                negative_rate decimal(5,4) NOT NULL DEFAULT 0.0000,
                passing_percent decimal(5,2) NULL,
                max_attempts int(10) unsigned NULL,
                randomize_questions tinyint(1) NOT NULL DEFAULT 0,
                randomize_answers tinyint(1) NOT NULL DEFAULT 0,
                questions_per_page tinyint(3) unsigned NOT NULL DEFAULT 1,
                proctored tinyint(1) NOT NULL DEFAULT 0,
                open_to_all tinyint(1) NOT NULL DEFAULT 0,
                review_policy varchar(16) NULL,
                opens_at datetime NULL,
                closes_at datetime NULL,
                ld_pro_quiz_id int(10) unsigned NULL,
                uses_default_time_limit tinyint(1) NOT NULL DEFAULT 0,
                uses_default_passing_percent tinyint(1) NOT NULL DEFAULT 0,
                uses_default_max_attempts tinyint(1) NOT NULL DEFAULT 0,
                uses_default_questions_per_page tinyint(1) NOT NULL DEFAULT 0,
                PRIMARY KEY  (id),
                UNIQUE KEY ld_quiz (ld_pro_quiz_id),
                UNIQUE KEY quiz_post (quiz_post_id)
            ) ENGINE=InnoDB {$collate};",

            // The app calls these \"topics\". Every quiz has at least one, so
            // there is no unsectioned path to special-case anywhere else.
            'CREATE TABLE ' . Tables::quizSections() . " (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                quiz_id bigint(20) unsigned NOT NULL,
                category_id bigint(20) unsigned NULL,
                title varchar(255) NOT NULL,
                position int(10) unsigned NOT NULL,
                max_evaluated int(10) unsigned NOT NULL DEFAULT 0,
                time_limit int(10) unsigned NULL,
                lock_on_expiry tinyint(1) NOT NULL DEFAULT 1,
                PRIMARY KEY  (id),
                UNIQUE KEY quiz_position (quiz_id, position),
                KEY quiz (quiz_id)
            ) ENGINE=InnoDB {$collate};",

            // The identity of a question is its pro_quiz_question row, NOT its
            // post.
            //
            // The design assumed every question also existed as an
            // sfwd-question post, on the strength of counts that differed by
            // only ~119.
            //
            // THAT ASSUMPTION WAS VERY NEARLY RIGHT, AND THIS COMMENT USED TO
            // SAY THE OPPOSITE.
            //
            // It read "27,035 rows and roughly 1,517 posts", and concluded
            // that LearnDash's 3.x "convert questions to post type" upgrade
            // had never finished - so the overwhelming majority of questions
            // existed only as table rows, and keying on the post discarded 94%
            // of the bank.
            //
            // wp_count_posts('sfwd-question') on the live site says 26,916
            // published. The difference from 27,035 is 119: the number the
            // design predicted. The upgrade did run. 1,517 was never a count
            // of posts at all - it was what get_posts() handed the importer,
            // and the importer's own retraction had already said the posts
            // exist. The number was left standing here anyway, which is how a
            // measurement of a bug turns into a fact about somebody's data.
            //
            // The decision it justifies is unchanged and still correct: 119
            // questions have no post, and keying on the post loses exactly
            // those 119. A small reason is still a sufficient one.
            //
            // So ld_question_id carries UNIQUE and question_post_id is
            // nullable. MySQL permits repeated NULLs in a unique index, so the
            // post key still prevents two questions claiming one post while
            // letting post-less questions through.
            // 1.17.0: category_id now points at turgee_question_categories.id,
            // a table this plugin owns, rather than carrying LearnDash's raw
            // pro_quiz_category.category_id verbatim. The old scheme worked
            // only as long as LearnDash's own category table was still
            // there to look a name up in - which it already is not on a
            // site that has deactivated LearnDash (see
            // project_learndash_deactivated_on_staging). QuestionImporter
            // now resolves LearnDash's category NAME through
            // QuestionCategoryWriter::getOrCreate() and stores the local id
            // it gets back, the same get-or-create-by-name shape the
            // Question Studio and CSV import use for a question this site
            // authored itself. Existing rows carry the old, now-foreign
            // numbering until the next "Import questions" run rewrites
            // them - the same re-run-to-migrate story every other importer
            // change in this file already tells.
            'CREATE TABLE ' . Tables::questionCategories() . " (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                name varchar(191) NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY name (name)
            ) ENGINE=InnoDB {$collate};",

            // difficulty (1.17.0) has no LearnDash original - the importer
            // narration in QuestionImporter.php never found such a column
            // on pro_quiz_question, because LearnDash does not have one.
            // Nullable with no default, same reasoning as hint/explanation:
            // silently labelling 27,035 unclassified legacy questions
            // "easy" would be a stronger claim than "nobody has said" and a
            // wrong one for most of them.
            'CREATE TABLE ' . Tables::questions() . " (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                question_post_id bigint(20) unsigned NULL,
                type varchar(32) NOT NULL,
                title varchar(255) NOT NULL,
                text longtext NOT NULL,
                text_alt longtext NULL,
                points decimal(10,4) NOT NULL DEFAULT 1.0000,
                negative_points decimal(10,4) NULL DEFAULT NULL,
                partial_marking tinyint(1) NOT NULL DEFAULT 0,
                category_id bigint(20) unsigned NULL,
                passage_id bigint(20) unsigned NULL,
                difficulty varchar(16) NULL,
                topic varchar(255) NULL,
                subtopic varchar(255) NULL,
                hint text NULL,
                explanation text NULL,
                explanation_alt text NULL,
                ld_question_id int(10) unsigned NULL,
                created_by bigint(20) unsigned NULL,
                updated_at datetime NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY ld_question (ld_question_id),
                UNIQUE KEY question_post (question_post_id),
                KEY category (category_id),
                KEY passage (passage_id),
                KEY difficulty (difficulty)
            ) ENGINE=InnoDB {$collate};",

            'CREATE TABLE ' . Tables::assignmentSubmissions() . " (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                step_id bigint(20) unsigned NOT NULL,
                user_id bigint(20) unsigned NOT NULL,
                body longtext NOT NULL,
                status varchar(16) NOT NULL DEFAULT 'submitted',
                score decimal(10,2) NULL,
                feedback text NULL,
                graded_by bigint(20) unsigned NULL,
                submitted_at datetime NOT NULL,
                graded_at datetime NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY step_user (step_id, user_id),
                KEY inbox (status, submitted_at),
                KEY by_student (user_id)
            ) ENGINE=InnoDB {$collate};",

            'CREATE TABLE ' . Tables::passages() . " (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                title varchar(191) NOT NULL,
                body longtext NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY title (title)
            ) ENGINE=InnoDB {$collate};",

            // Normalised out of WpProQuiz's serialized answer_data blob.
            'CREATE TABLE ' . Tables::questionAnswers() . " (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                question_id bigint(20) unsigned NOT NULL,
                position tinyint(3) unsigned NOT NULL,
                text text NOT NULL,
                text_alt text NULL,
                is_correct tinyint(1) NOT NULL DEFAULT 0,
                points decimal(10,4) NULL,
                match_text text NULL,
                PRIMARY KEY  (id),
                KEY question_order (question_id, position)
            ) ENGINE=InnoDB {$collate};",

            'CREATE TABLE ' . Tables::quizPools() . " (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                quiz_id bigint(20) unsigned NOT NULL,
                section_id bigint(20) unsigned NOT NULL DEFAULT 0,
                category_id bigint(20) unsigned NOT NULL,
                pick_count int(10) unsigned NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY quiz_section (quiz_id, section_id)
            ) ENGINE=InnoDB {$collate};",

            'CREATE TABLE ' . Tables::quizQuestions() . " (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                quiz_id bigint(20) unsigned NOT NULL,
                section_id bigint(20) unsigned NOT NULL,
                question_id bigint(20) unsigned NOT NULL,
                position int(10) unsigned NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY quiz_question (quiz_id, question_id),
                KEY section_order (section_id, position)
            ) ENGINE=InnoDB {$collate};",

            // time_spent_seconds (schema 1.8.0) holds ONE figure for the whole
            // attempt, rather than leaving it to be summed from
            // turgee_attempt_answers.time_spent_seconds.
            //
            // Summing was the original design and live data killed it.
            // LearnDash's per-question `question_time` totals 3,539,023,034
            // seconds across this site: 180 rows carry values as large as
            // 19,653,014, which is 227 days on a single question, and they
            // account for 99.96% of the total. The remaining rows average one
            // to two seconds per question, which is not credible either. The
            // column is untrustworthy at that grain in both directions.
            //
            // LearnDash's own whole-attempt `timespent` in usermeta IS credible
            // - 29s, 55s, 772s, 10864s - and is the figure its dashboard
            // displayed for years, so that is what belongs here.
            'CREATE TABLE ' . Tables::attempts() . " (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                quiz_id bigint(20) unsigned NOT NULL,
                course_id bigint(20) unsigned NULL,
                user_id bigint(20) unsigned NOT NULL,
                started_at datetime NOT NULL,
                ends_at datetime NULL,
                submitted_at datetime NULL,
                status varchar(20) NOT NULL DEFAULT 'in_progress',
                score decimal(10,2) NULL,
                max_score decimal(10,2) NULL,
                correct_count int(11) NULL,
                wrong_count int(11) NULL,
                unanswered_count int(11) NULL,
                not_evaluated_count int(11) NULL DEFAULT 0,
                time_spent_seconds int(10) unsigned NULL,
                question_snapshot longtext NULL,
                violation_count int(10) unsigned NOT NULL DEFAULT 0,
                excluded_from_limit tinyint(1) NOT NULL DEFAULT 0,
                PRIMARY KEY  (id),
                KEY quiz (quiz_id),
                KEY status (status),
                KEY user_quiz (user_id, quiz_id),
                KEY user_course (user_id, course_id)
            ) ENGINE=InnoDB {$collate};",

            'CREATE TABLE ' . Tables::attemptSections() . " (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                attempt_id bigint(20) unsigned NOT NULL,
                section_id bigint(20) unsigned NOT NULL,
                started_at datetime NULL,
                ends_at datetime NULL,
                submitted_at datetime NULL,
                time_spent_seconds int(10) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (id),
                UNIQUE KEY attempt_section (attempt_id, section_id),
                KEY attempt (attempt_id)
            ) ENGINE=InnoDB {$collate};",

            // UNIQUE (attempt_id, question_id) is the fix for a defect in the
            // live wp_lem_attempt_answers table, which has no such key: a
            // double-submit or a retried request stores the same question
            // twice and every score derived from it is quietly wrong. The
            // replacement must not inherit that.
            //
            // `evaluated` DEFAULTs to 1 for the same fail-safe reason as
            // turgee_progress.source: a writer that forgets the column must not
            // silently discard a student's correct answers.
            'CREATE TABLE ' . Tables::attemptAnswers() . " (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                attempt_id bigint(20) unsigned NOT NULL,
                quiz_id bigint(20) unsigned NOT NULL,
                section_id bigint(20) unsigned NOT NULL,
                question_id bigint(20) unsigned NOT NULL,
                selected longtext NULL,
                filled longtext NULL,
                status varchar(20) NOT NULL DEFAULT 'not_visited',
                is_correct tinyint(1) NULL,
                points_awarded decimal(10,2) NULL,
                evaluated tinyint(1) NOT NULL DEFAULT 1,
                time_spent_seconds int(10) unsigned NOT NULL DEFAULT 0,
                answer_sequence int(10) unsigned NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY attempt_question (attempt_id, question_id),
                KEY attempt (attempt_id),
                KEY attempt_section (attempt_id, section_id),
                KEY question_stats (question_id, is_correct)
            ) ENGINE=InnoDB {$collate};",

            // ---------------------------------------------------------------
            // Products, entitlements. Schema 1.11.0, sub-project #7.
            // ---------------------------------------------------------------

            // ld_group_id / ld_bundle_course_id are the idempotency keys for
            // the two importers this schema anticipates: a LearnDash `groups`
            // post, or a course post that nests others in ld_course_steps.
            // Both nullable and UNIQUE, so a natively-authored product (no
            // LearnDash origin at all) is not a special case - the same
            // reasoning as turgee_questions.question_post_id.
            'CREATE TABLE ' . Tables::products() . " (
                id                   bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                product_post_id      bigint(20) unsigned NULL,
                play_product_id      varchar(64) NULL,
                ld_group_id          bigint(20) unsigned NULL,
                ld_bundle_course_id  bigint(20) unsigned NULL,
                sku                  varchar(64) NOT NULL,
                title                varchar(255) NOT NULL,
                billing_type         varchar(16) NOT NULL DEFAULT 'one_time',
                price                decimal(10,2) NOT NULL,
                compare_at_price     decimal(10,2) NULL,
                marketing_copy       varchar(255) NULL,
                access_days          int(10) unsigned NULL,
                access_starts_at     date NULL,
                access_ends_at       date NULL,
                status               varchar(16) NOT NULL DEFAULT 'draft',
                PRIMARY KEY  (id),
                UNIQUE KEY sku (sku),
                UNIQUE KEY ld_group (ld_group_id),
                UNIQUE KEY ld_bundle_course (ld_bundle_course_id),
                UNIQUE KEY product_post (product_post_id),
                UNIQUE KEY play_product (play_product_id)
            ) ENGINE=InnoDB {$collate};",

            // A product contains courses and/or other products. Nesting is
            // how a combo references a pack rather than repeating its
            // courses; ProductExpansion walks this with a cycle guard.
            'CREATE TABLE ' . Tables::productItems() . " (
                id         bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                product_id bigint(20) unsigned NOT NULL,
                item_type  varchar(16) NOT NULL,
                item_id    bigint(20) unsigned NOT NULL,
                position   int(10) unsigned NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY product_item (product_id, item_type, item_id),
                KEY product_order (product_id, position)
            ) ENGINE=InnoDB {$collate};",

            // One row per GRANT, not per (user, course) - the case that
            // breaks a per-course model is two overlapping purchases refunded
            // independently. live_access answers 'does any live grant exist'
            // in one indexed seek; revocation is always a timestamp, never a
            // delete, because refunds and chargebacks get disputed.
            //
            // grant_idempotency (schema 1.12.0) is what lets
            // EntitlementGrant::grant() survive a retried webhook: the same
            // (user, source, source_ref) resolving to the same course a
            // second time must not write a second row. user_id is part of the
            // key because source_ref is NOT globally unique on its own -
            // GroupAccessImporter gives every member of a group the same
            // 'ld:group:<id>' reference, and a key without user_id would let
            // the second student's row collide with the first's.
            // source_ref repeats NULL freely (MySQL/MariaDB do not enforce
            // uniqueness across NULLs), which is correct for 'manual' grants
            // with no reference to give - EntitlementGrant checks those for
            // duplicates itself rather than relying on this index for them.
            'CREATE TABLE ' . Tables::entitlements() . " (
                id         bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                user_id    bigint(20) unsigned NOT NULL,
                course_id  bigint(20) unsigned NOT NULL,
                product_id bigint(20) unsigned NULL,
                source     varchar(32) NOT NULL,
                source_ref varchar(191) NULL,
                granted_at datetime NOT NULL,
                starts_at  datetime NULL,
                expires_at datetime NULL,
                revoked_at datetime NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY grant_idempotency (user_id, source, source_ref, course_id),
                KEY live_access (user_id, course_id, revoked_at, expires_at),
                KEY by_product (product_id),
                KEY by_source (source, source_ref)
            ) ENGINE=InnoDB {$collate};",

            // Lesson/topic time tracking, schema 1.18.0. One row per
            // (user, step), not per visit or per day - TimeLog::record()
            // accumulates into it via ON DUPLICATE KEY UPDATE, so the row
            // count never grows with how often somebody studies, only with
            // how many distinct lessons/topics they have ever spent time
            // on. course_id is denormalised onto every row purely so a
            // course total is one indexed SUM rather than a join back
            // through turgee_course_structure/turgee_lesson_structure for every
            // read.
            'CREATE TABLE ' . Tables::timeLog() . " (
                id         bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                user_id    bigint(20) unsigned NOT NULL,
                course_id  bigint(20) unsigned NOT NULL,
                step_id    bigint(20) unsigned NOT NULL,
                step_type  varchar(16) NOT NULL,
                seconds    bigint(20) unsigned NOT NULL DEFAULT 0,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY user_step (user_id, step_id),
                KEY user_course (user_id, course_id)
            ) ENGINE=InnoDB {$collate};",

            // Course and product ratings, schema 1.20.0.
            //
            // subject_type/subject_id RATHER THAN course_id. the site owner asked for
            // "a rating system for course/product", and a product is not a
            // course - it is a row in turgee_products that may bundle several.
            // One polymorphic pair keeps both in one table, one aggregate
            // query and one admin screen, and means Turgor Exam Engine Pro can show
            // a product's rating without this table changing shape. Free
            // itself only ever writes 'course' - see Write\Ratings::mayRate()
            // for the seam Pro answers.
            //
            // UNIQUE (subject_type, subject_id, user_id) IS THE WHOLE
            // INTEGRITY MODEL. One student, one score, changed as often as
            // they like. Without it a page with a form on it is a ballot box
            // anyone can stuff by pressing submit twice, and an average
            // computed from that is worse than no average at all.
            //
            // score IS SEPARATE FROM comment, AND comment IS OPTIONAL. Most
            // students will give a score and nothing else; demanding prose
            // is how a rating widget gets a response rate of two percent.
            //
            // status EXISTS FOR ABUSE, not for a moderation queue. It
            // defaults to 'published' so a rating counts the moment it is
            // given; an editor can set 'hidden' on one that should not be on
            // the site, and a site that wants every rating held first filters
            // turgee_lms_rating_default_status.
            'CREATE TABLE ' . Tables::ratings() . " (
                id           bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                subject_type varchar(16) NOT NULL,
                subject_id   bigint(20) unsigned NOT NULL,
                user_id      bigint(20) unsigned NOT NULL,
                score        tinyint(3) unsigned NOT NULL,
                comment      text NULL,
                status       varchar(16) NOT NULL DEFAULT 'published',
                created_at   datetime NOT NULL,
                updated_at   datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY one_per_student (subject_type, subject_id, user_id),
                KEY subject (subject_type, subject_id, status),
                KEY by_student (user_id)
            ) ENGINE=InnoDB {$collate};",

            // "This is wrong" - student-filed reports against one lesson or
            // one quiz question, schema 1.20.0. the site owner: "lesson report, quiz
            // questions report in quiz review page to admin with comment what
            // is error".
            //
            // context/subject_id, THE SAME POLYMORPHIC SHAPE AS RATINGS ABOVE
            // AND FOR A DIFFERENT REASON. A rating is polymorphic because two
            // kinds of thing can be rated; this is polymorphic because the
            // two ids are not even the same NUMBERING - a 'lesson' report's
            // subject_id is a WordPress post id, a 'question' report's is a
            // turgee_questions.id. Storing them in one column without the
            // discriminator beside it would produce an admin screen that
            // links post 412 for a report about question 412.
            //
            // attempt_id IS WHERE THE STUDENT SAW IT, and is the reason a
            // question report can be trusted at all: the API refuses a report
            // for an attempt that is not the caller's, which stops anyone
            // walking the question bank by id from a page they never sat. It
            // is also the single most useful thing an editor can be handed -
            // the exact paper, with the exact answer the student gave.
            //
            // course_id IS DENORMALISED, nullable, and only ever a hint. A
            // lesson can sit in two courses; the one recorded is the one the
            // student was reading it in, which is what an editor needs to
            // reproduce the problem, not a claim about where the lesson
            // belongs.
            //
            // NO 'in progress' STATE. new -> resolved or dismissed, and an
            // admin_note saying what was done. A four-state workflow on a
            // queue that will usually hold single figures is ceremony; the
            // note is what an editor actually re-reads six weeks later.
            'CREATE TABLE ' . Tables::contentReports() . " (
                id          bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                context     varchar(16) NOT NULL,
                subject_id  bigint(20) unsigned NOT NULL,
                course_id   bigint(20) unsigned NULL,
                attempt_id  bigint(20) unsigned NULL,
                user_id     bigint(20) unsigned NOT NULL,
                reason      varchar(32) NOT NULL,
                comment     text NOT NULL,
                status      varchar(16) NOT NULL DEFAULT 'new',
                admin_note  text NULL,
                created_at  datetime NOT NULL,
                resolved_at datetime NULL,
                resolved_by bigint(20) unsigned NULL,
                PRIMARY KEY  (id),
                KEY inbox (status, created_at),
                KEY subject (context, subject_id),
                KEY by_student (user_id, created_at)
            ) ENGINE=InnoDB {$collate};",

            // A lesson's or topic's concept videos, schema 1.27.0. See the
            // schema docblock. One row per video; no rows means no video.
            //
            // position IS THE VIDEO'S NUMBER, NOT ITS ORDER ON THE PAGE: the
            // n in [turgee_video n="2"], so it never changes once given -
            // removing video 2 must not turn video 3's tag into video 2's.
            // Where each one shows is wherever its tag is in the text; one
            // with no tag shows above the lesson.
            //
            // source IS WHAT THE EDITOR TYPED, NOT NECESSARILY A URL TO HAND
            // OUT: a full URL used as it is (a media library file), or a CDN
            // path that Turgor Exam Engine Pro's video hosting signs per
            // request - see Read\LessonVideoUrls. A signed URL expires, so
            // storing one would store something already on its way to
            // breaking.
            //
            // chapters IS JSON, [{"title": "...", "start": seconds}], in
            // order - written only by Write\LessonVideos, which validates it.
            'CREATE TABLE ' . Tables::lessonVideos() . " (
                step_id          bigint(20) unsigned NOT NULL,
                position         smallint(5) unsigned NOT NULL,
                title            varchar(200) NULL,
                source           varchar(2048) NOT NULL,
                attachment_id    bigint(20) unsigned NULL,
                poster           varchar(2048) NULL,
                duration_seconds int(10) unsigned NULL,
                chapters         longtext NULL,
                updated_at       datetime NOT NULL,
                PRIMARY KEY  (step_id, position)
            ) ENGINE=InnoDB {$collate};",

            // Every Google Play unlock attempt, schema 1.28.0 - see the
            // version-history comment above SCHEMA_VERSION for why this
            // exists. UPDATED IN PLACE, NOT APPENDED: user_token is UNIQUE
            // on (user_id, purchase_token) and UnlockCourse::handle()
            // upserts into it (ON DUPLICATE KEY UPDATE), so a retried call
            // for the same purchase - a flaky app connection, a student
            // reopening the app - moves the SAME row through its states
            // rather than piling up a new one each time.
            //
            // product_id IS NULLABLE AND DELIBERATELY NOT A FOREIGN KEY TO
            // turgee_products. A SKU that verifies against Google but has no
            // turgee_products row yet (not configured, or configured AFTER
            // the purchase) must still be logged - that is exactly the
            // "stuck, invisible" case this table exists to surface - so
            // resolution failure is recorded as a NULL product_id plus a
            // 'failed' status and message, never a write that silently
            // does not happen.
            'CREATE TABLE ' . Tables::playPurchaseLog() . " (
                id              bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                user_id         bigint(20) unsigned NOT NULL,
                play_product_id varchar(64) NOT NULL,
                product_id      bigint(20) unsigned NULL,
                purchase_token  varchar(191) NOT NULL,
                status          varchar(16) NOT NULL,
                message         text NULL,
                created_at      datetime NOT NULL,
                updated_at      datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY user_token (user_id, purchase_token),
                KEY by_status (status, updated_at),
                KEY by_product (product_id)
            ) ENGINE=InnoDB {$collate};",
        ];
    }
}
