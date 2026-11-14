<?php
declare(strict_types=1);

namespace Turgor\LMS\Content;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Whether lesson videos show inside their lessons - on the website, and in
 * the app, as two separate switches.
 *
 * WHY TWO. A site with an app may give videos their own screen there (a
 * Watch tab) and not want them repeated inside each app lesson, while
 * students on the website - where there is no such tab - still need them in
 * the lesson. A site with no app only ever needs the website switch.
 *
 * WEBSITE (option/filter turgee_lesson_videos_website): the players above a
 * lesson and at each [turgee_video] tag. Checked by Content\LessonPage and
 * Render\LessonVideoTag outside app mode.
 *
 * APP (option/filter turgee_lesson_videos_app): `videos` / `video` in
 * GET lessons/{id}, the lb-video-slot placeholders in its `content`, and
 * `has_video` in the syllabus routes. Checked by Read\LessonReader,
 * Render\LessonVideoTag in app mode, and Api\Handlers\Lessons / Outline.
 *
 * NOTHING IS DELETED, AND THE READERS ARE NOT GATED. The videos stay in
 * turgee_lesson_videos and the lesson editor's "Lesson videos" box, and
 * LessonVideoReader / LessonVideoUrls answer as before, so code that reads
 * the table for its own purposes (an app's separate video tab) keeps
 * working whichever way these are set. Both are on by default.
 */
final class LessonVideoDisplay
{
    public const WEBSITE_OPTION = 'turgee_lesson_videos_website';
    public const APP_OPTION     = 'turgee_lesson_videos_app';

    public static function onWebsite(): bool
    {
        return (bool) apply_filters(
            'turgee_lesson_videos_website',
            get_option(self::WEBSITE_OPTION, 'yes') !== 'no'
        );
    }

    public static function inApp(): bool
    {
        return (bool) apply_filters(
            'turgee_lesson_videos_app',
            get_option(self::APP_OPTION, 'yes') !== 'no'
        );
    }

    /*
     * Autoloaded: read on every lesson page and every app syllabus request,
     * so once saved it costs no query of its own. Never saved, it is one
     * options lookup per request (WordPress then remembers it is missing).
     */
    public static function setOnWebsite(bool $shown): void
    {
        update_option(self::WEBSITE_OPTION, $shown ? 'yes' : 'no', true);
    }

    public static function setInApp(bool $shown): void
    {
        update_option(self::APP_OPTION, $shown ? 'yes' : 'no', true);
    }
}
