<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Content\LessonVideoDisplay;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Render\LessonVideoTag;
use Turgor\LMS\Render\StepContents;
use Turgor\LMS\Schema\Tables;

/**
 * One lesson's rendered body, from our own code.
 *
 * WHY THE SOURCE IS ELEMENTOR AND NOT post_content
 *
 * The legacy learned this the expensive way and wrote it down: post_content was
 * confirmed, by comparing against View Source on the live site, to be MISSING
 * the .tg-card wrapper divs the real page has. Elementor's source of truth is
 * _elementor_data and post_content is a mirror of it that can go stale. The
 * survey put numbers on that - 82 of 219 lessons are Elementor documents, and
 * every one of them also carries post_content, so reading the wrong column
 * would return something that looks plausible and is wrong.
 *
 * Elementor is not being removed, so calling its renderer is not a dependency
 * worth avoiding. What is being removed is the dependency on lb-app-api.php,
 * which is in no repository and is edited over cPanel.
 *
 * WHAT HAPPENS WITHOUT ELEMENTOR
 *
 * post_content, exactly as the legacy falls back. For the 137 lessons that are
 * not Elementor documents that is the only source there ever was.
 *
 * THE H5P CONTRACT, WHICH IS THE EASIEST THING HERE TO BREAK SILENTLY
 *
 * The app scans the returned HTML for `action=h5p_embed...id=N`, downloads
 * those decks and renders them as a native carousel, then strips the iframes
 * out of the WebView. Two different inputs have to end up in that one shape:
 *
 *   a literal [h5p id="19"]      lessons that pasted the shortcode as text.
 *                                107 of 219 lessons on this site.
 *   Elementor's own rendering    its shortcode widget renders H5P into
 *                                <div class="elementor-shortcode"> with a
 *                                data-content-id, so the literal never appears
 *                                and a check for the shortcode alone misses it
 *                                entirely.
 *
 * Miss either and the carousel is empty on a lesson that otherwise looks
 * completely fine, which is a failure nobody reports because nothing is
 * visibly broken.
 */
final class LessonReader
{
    /**
     * @param string $lang What the app asked for in `lang`, as sent (a
     *                     language code, say), '' for none. This plugin
     *                     does nothing with it but hand it to the
     *                     turgee_lesson_app_source and turgee_lesson_app_detail
     *                     filters.
     *
     * @return array<string, mixed>|null Null when the lesson does not exist.
     */
    public static function detail(int $lessonId, string $lang = ''): ?array
    {
        $post = get_post($lessonId);

        if (! $post instanceof \WP_Post) {
            return null;
        }

        $hasH5p = false;

        // A [turgee_video n="2"] tag becomes the placeholder the app draws
        // its own player over - see Render\LessonVideoTag. The whole pipeline
        // runs in app mode, autop()'s do_shortcode() included: a tag first
        // rendered there in website mode came out as nothing (a REST request
        // has no current post), and the app then put that video at the top.
        $html = LessonVideoTag::forApp(static function () use ($lessonId, $post, $lang, &$hasH5p): string {
            // Tags become placeholders before wpautop() too, so it sees a
            // block <div> rather than a line of text to wrap in a <p>.
            $raw = LessonVideoTag::forApp(static function () use ($lessonId, $post, $lang): string {
                /**
                 * Filters the app's lesson body BEFORE it is prepared for
                 * the app, so a replacement goes through the same H5P,
                 * video-tag and paragraph handling as the original. The
                 * app-side twin of turgee_lesson_body; an add-on can answer
                 * it with the lesson in a second language, for one.
                 *
                 * @param string $raw      The lesson's source (Elementor's
                 *                         output for an Elementor lesson,
                 *                         else post_content).
                 * @param int    $lessonId The lesson.
                 * @param string $lang     The request's `lang`, '' for none.
                 */
                return (string) apply_filters('turgee_lesson_app_source', self::source($lessonId, $post), $lessonId, $lang);
            });

            [$raw, $hasH5p] = self::normaliseH5p($raw);

            $raw = LessonHtml::stripDocumentWrappers($raw);
            $raw = LessonHtml::scopeChapterStyles($raw);

            return LessonHtml::autop($raw);
        });

        $html   = LessonHtml::sortHeadings($html);

        /**
         * The app's lesson body, for an add-on whose blocks need a different
         * shape in the app than on the website: Course Studio turns its
         * maths into what the app's MathJax reads, for one. Runs before the
         * empty video slots are removed. Scripts in it never run in the app.
         *
         * @param string $html     The lesson body.
         * @param int    $lessonId The lesson.
         */
        $html = (string) apply_filters('turgee_lesson_app_html', $html, $lessonId);
        // Settings > Videos inside lessons, "In the app" off: the lesson
        // reads as one with no video (the app may show them elsewhere).
        $videos = LessonVideoDisplay::inApp() ? LessonVideoReader::forStudent($lessonId) : [];

        // No blank box for a tag whose video is gone or cannot play.
        $html = LessonVideoTag::withoutEmptySlots($html, array_column($videos, 'n'));

        // A lesson that only groups topics and quizzes has no body. The
        // website lists them under it; the app got "" and a blank screen.
        if ($videos === [] && ! $hasH5p && self::isBlank($html)) {
            $outline = StepContents::outline($lessonId);
            $html    = $outline !== '' ? $outline : self::courseLink($lessonId, $html);
        }

        /**
         * A script for the app to run once the lesson body is in place, for
         * an add-on whose blocks need one: Course Studio's quick check and
         * labelled diagram, for one. The app runs only this, never a script
         * inside the lesson. Sent as `content_js`, and left out when empty;
         * an app that does not know the field ignores it.
         *
         * @param string $js       The script, '' for none.
         * @param int    $lessonId The lesson.
         */
        $js = (string) apply_filters('turgee_lesson_app_js', '', $lessonId);

        $detail = [
            'id'          => $lessonId,
            'title'       => (string) get_the_title($lessonId),
            'content'     => $html,
            'content_css' => LessonChrome::css(),
            'has_h5p'     => $hasH5p,
            'view_url'    => get_permalink($lessonId),

            // The lesson's videos, each placed in `content` by a
            // <div class="lb-video-slot" data-lb-video="n">, or above the
            // lesson when it has none. Safe to include here only because
            // this method's one caller, LessonDetail, sits behind a
            // permission callback that has already checked the reader may
            // open the lesson - see LessonVideoReader::forStudent().
            'videos'      => $videos,

            // The first of them, for an app build from before a lesson
            // could have more than one.
            'video'       => $videos[0] ?? null,
        ];

        if (trim($js) !== '') {
            $detail['content_js'] = $js;
        }

        /**
         * Filters the whole lesson response, last. For an add-on that adds
         * fields the app can read - the lesson's other languages and which
         * one `content` is in, for one - or changes `title` to match a
         * replaced body. The keys above are the app's contract: change
         * their values, never remove them.
         *
         * @param array<string, mixed> $detail   The response.
         * @param int                  $lessonId The lesson.
         * @param string               $lang     The request's `lang`, '' for none.
         */
        $filtered = apply_filters('turgee_lesson_app_detail', $detail, $lessonId, $lang);

        return is_array($filtered) ? $filtered + $detail : $detail;
    }

    /**
     * Records that this student opened this lesson.
     *
     * The legacy calls learndash_activity_start_lesson() here, which is the
     * ONLY place a "last touched" signal is produced on this site - and it
     * writes it into LearnDash, where it dies with the plugin.
     *
     * That is also the gap behind a divergence already noted on the dashboard:
     * the legacy's "continue learning" tile reads MAX(activity_updated) across
     * any activity, while turgee_course_progress_cache.last_accessed_at is derived
     * from completions only. So a student who opened a lesson and did not
     * finish it looks untouched to us and recently-active to LearnDash.
     *
     * Writing our own closes that without needing LearnDash. Deliberately does
     * NOT touch the progress figures beside it - opening a lesson is not
     * progress, and a cache row is created if absent precisely so a student's
     * first-ever lesson still registers.
     */
    public static function recordAccess(int $userId, int $courseId): void
    {
        global $wpdb;

        if ($userId <= 0 || $courseId <= 0) {
            return;
        }

        $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (user_id, course_id, last_accessed_at)
             VALUES (%d, %d, %s)
             ON DUPLICATE KEY UPDATE last_accessed_at = VALUES(last_accessed_at)',
            Tables::progressCache(),
            $userId,
            $courseId,
            gmdate('Y-m-d H:i:s')
        ));
    }

    /**
     * A bundle's empty lesson whose link is another course's address - the
     * website opens that course. The app cannot leave a lesson for a course,
     * so it says which course to open rather than showing nothing.
     */
    private static function courseLink(int $lessonId, string $html): string
    {
        $courseId = url_to_postid((string) get_permalink($lessonId));

        // Not when it links to its own course: a bundle keeps such a lesson
        // on purpose (it is what makes the app show the bundle's card), and
        // "open the course you are in" helps nobody.
        if ($courseId <= 0 || $courseId === $lessonId || get_post_type($courseId) !== Types::course()
            || in_array($courseId, CourseAccess::courseIdsForStep($lessonId), true)) {
            return $html;
        }

        return '<p>' . esc_html(sprintf(
            /* translators: %s: course title */
            __('This part is a course of its own. Open "%s" from your courses.', 'turgor-exam-engine'),
            get_the_title($courseId)
        )) . '</p>';
    }

    /** No text and nothing visual - styles and wrapper divs only, or nothing. */
    private static function isBlank(string $html): bool
    {
        if (preg_match('/<(?:img|iframe|video|audio|svg|object|embed|canvas|math|table)\b/i', $html) === 1) {
            return false;
        }

        $text = (string) preg_replace('/<(style|script)\b[^>]*>.*?<\/\1>/is', '', $html);

        return trim(html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\n\r\0\x0B\u{00A0}") === '';
    }

    private static function source(int $lessonId, \WP_Post $post): string
    {
        if (! class_exists('\Elementor\Plugin')) {
            return (string) $post->post_content;
        }

        $document = \Elementor\Plugin::$instance->documents->get($lessonId);

        if ($document === false || $document === null || ! $document->is_built_with_elementor()) {
            return (string) $post->post_content;
        }

        return (string) \Elementor\Plugin::$instance->frontend->get_builder_content_for_display($lessonId);
    }

    /**
     * Both H5P shapes, into the one the app can find.
     *
     * @return array{0:string, 1:bool}
     */
    private static function normaliseH5p(string $content): array
    {
        $hasH5p = false;

        if (has_shortcode($content, 'h5p')) {
            $hasH5p  = true;
            $content = (string) preg_replace_callback(
                '/\[h5p\s+id="?(\d+)"?\]/i',
                static fn (array $m): string => self::embed((int) $m[1]),
                $content
            );
        }

        if (preg_match('/data-content-id="(\d+)"/', $content) === 1) {
            $hasH5p  = true;
            $content = (string) preg_replace_callback(
                '/<div class="elementor-shortcode">\s*<div class="h5p-iframe-wrapper">.*?data-content-id="(\d+)".*?<\/div>\s*<\/div>/is',
                static fn (array $m): string => self::embed((int) $m[1]),
                $content
            );
        }

        return [$content, $hasH5p];
    }

    private static function embed(int $contentId): string
    {
        $url = add_query_arg(
            ['action' => 'h5p_embed', 'id' => $contentId],
            admin_url('admin-ajax.php')
        );

        return '<div style="width:100%; margin:20px 0;"><iframe src="' . esc_url($url)
            . '" width="100%" height="450" frameborder="0" allowfullscreen="allowfullscreen"></iframe></div>';
    }
}
