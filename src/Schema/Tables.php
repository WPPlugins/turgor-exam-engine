<?php
declare(strict_types=1);

namespace Turgor\LMS\Schema;

if (! defined('ABSPATH')) {
    exit;
}

final class Tables
{
    private static function name(string $suffix): string
    {
        global $wpdb;

        return $wpdb->prefix . 'turgee_' . $suffix;
    }

    public static function sections(): string        { return self::name('sections'); }
    public static function courseStructure(): string { return self::name('course_structure'); }
    public static function lessonStructure(): string { return self::name('lesson_structure'); }
    public static function progress(): string        { return self::name('progress'); }
    public static function enrollment(): string      { return self::name('enrollment'); }
    public static function progressCache(): string   { return self::name('course_progress_cache'); }
    public static function courseAccess(): string    { return self::name('course_access'); }
    public static function lessonSamples(): string   { return self::name('lesson_samples'); }
    public static function lessonVideos(): string    { return self::name('lesson_videos'); }

    // Quiz engine (schema 1.4.0). The question bank is shared across
    // quizzes, which is why questions and their placement are separate
    // tables rather than one.
    public static function quizzes(): string         { return self::name('quizzes'); }
    public static function quizSections(): string    { return self::name('quiz_sections'); }
    public static function questions(): string       { return self::name('questions'); }
    public static function questionAnswers(): string { return self::name('question_answers'); }
    public static function questionCategories(): string { return self::name('question_categories'); }
    public static function quizQuestions(): string   { return self::name('quiz_questions'); }
    public static function quizPools(): string       { return self::name('quiz_pools'); }
    public static function passages(): string        { return self::name('passages'); }
    public static function assignmentSubmissions(): string { return self::name('assignment_submissions'); }
    public static function attempts(): string        { return self::name('attempts'); }
    public static function attemptSections(): string { return self::name('attempt_sections'); }
    public static function attemptAnswers(): string  { return self::name('attempt_answers'); }

    // Products, entitlements (schema 1.11.0). The same course sellable inside
    // several products at several prices - see the design spec - which is why
    // price lives here and never on turgee_course_access or a course post.
    public static function products(): string      { return self::name('products'); }
    public static function productItems(): string  { return self::name('product_items'); }
    public static function entitlements(): string  { return self::name('entitlements'); }

    // Time tracking (schema 1.18.0).
    public static function timeLog(): string { return self::name('time_log'); }

    // Student feedback (schema 1.20.0). Two tables rather than one, because a
    // rating and a report are opposite things wearing similar clothes: a
    // rating is a public score, one row per student per subject, replaced when
    // they change their mind; a report is a private ticket, many per student,
    // that an editor works through and closes. See the comments above each
    // CREATE TABLE in Installer.
    public static function ratings(): string        { return self::name('ratings'); }
    public static function contentReports(): string { return self::name('content_reports'); }

    // One row per Google Play unlock attempt, keyed by (user, purchase
    // token) and updated in place on a retry - the "orders" ledger Play
    // Billing itself has no equivalent of (schema 1.27.0). See the
    // comment above its CREATE TABLE in Installer.
    public static function playPurchaseLog(): string { return self::name('play_purchase_log'); }
}
