<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Assets;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Read\LessonVideoEmbed;
use Turgor\LMS\Read\LessonVideoReader;
use Turgor\LMS\Read\LessonVideoUrls;
use Turgor\LMS\Render\LessonVideoTag;
use Turgor\LMS\Write\LessonVideos;
use WP_Post;

/**
 * "Lesson videos" on the lesson and topic editor: each video's address, its
 * title, poster, length and chapters, and the [turgee_video n="2"] tag that
 * places it in the lesson text. Saved with the post, into
 * turgee_lesson_videos, the same way the course builder saves with the
 * course - no autosaving, nothing written until Update.
 *
 * A lesson with several subtopics has a video for each: one row per video,
 * an empty row at the end for the next one (and "Add another video" with the
 * script on). A video with no tag in the text shows above the lesson.
 *
 * The video itself is not uploaded here. "Choose video" picks a media
 * library file; a path on a video CDN works too once Turgor Exam Engine
 * Pro's video hosting is set up to sign it - see LessonVideoUrls.
 */
final class LessonVideoBox
{
    public const NONCE = 'turgee_lesson_video';

    public const FIELD = 'turgee_videos';

    public static function boot(): void
    {
        foreach (Types::steps() as $type) {
            add_action('add_meta_boxes_' . $type, [self::class, 'addMetaBox']);
            add_action('save_post_' . $type, [self::class, 'save'], 10, 2);
        }

        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
    }

    public static function addMetaBox(WP_Post $post): void
    {
        add_meta_box(
            'turgee-lesson-video',
            __('Lesson videos', 'turgor-exam-engine'),
            [self::class, 'render'],
            $post->post_type,
            'normal',
            'high'
        );
    }

    public static function enqueue(string $hook): void
    {
        if (! in_array($hook, ['post.php', 'post-new.php'], true)) {
            return;
        }

        if (! in_array(get_post_type(), Types::steps(), true)) {
            return;
        }

        // "Choose video" and "Choose image".
        wp_enqueue_media();

        wp_enqueue_script(
            'turgee-lesson-video-admin',
            Assets::url() . 'lesson-video-admin.js',
            [],
            Assets::version('lesson-video-admin.js'),
            true
        );

        wp_localize_script('turgee-lesson-video-admin', 'turgeeLessonVideo', [
            'inserted' => __('Inserted', 'turgor-exam-engine'),
            'copied'   => __('Copied', 'turgor-exam-engine'),
        ]);
    }

    public static function render(WP_Post $post): void
    {
        $stored = LessonVideoReader::stored($post->ID);

        wp_nonce_field(self::NONCE, self::NONCE);

        // Sent with every real save of this form, so a save WITHOUT it (Quick
        // Edit, a bulk status change) is told apart from one that cleared
        // every field - see save().
        echo '<input type="hidden" name="turgee_video_present" value="1">';

        echo '<p class="description">' . esc_html__(
            'One row per video. Put a video\'s tag in the lesson text where it should play - next to its subtopic\'s heading, say. A video whose tag is not in the text plays above the lesson, or below it if Settings > Videos inside lessons says so. To remove a video, empty its Video field.',
            'turgor-exam-engine'
        ) . '</p>';

        // Tags in the saved text with no video behind them play nothing -
        // say so, rather than leave the editor to find the gap on the page.
        $tagged  = LessonVideoTag::numbersIn((string) $post->post_content);
        $orphans = array_values(array_diff($tagged, array_column($stored, 'position')));

        if ($orphans !== []) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html(sprintf(
                /* translators: %s: tags such as [turgee_video n="3"] */
                __('The lesson text has a tag for a video that is not set here, so nothing plays there: %s. Add the video below, or remove the tag from the text.', 'turgor-exam-engine'),
                implode(', ', array_map(static fn (int $n): string => '[' . LessonVideoTag::SHORTCODE . ' n="' . $n . '"]', $orphans))
            )) . '</p></div>';
        }

        echo '<div data-tg-videos>';

        $next = 1;

        foreach ($stored as $index => $video) {
            self::renderRow($post->ID, $index, $video, false, in_array($video['position'], $tagged, true));
            $next = max($next, $video['position'] + 1);
        }

        // The empty row for the next video. The script clones it for "Add
        // another video"; without the script, save and a new one appears.
        self::renderRow($post->ID, count($stored), [
            'position'      => $next,
            'title'         => null,
            'source'        => '',
            'attachment_id' => null,
            'poster'        => null,
            'duration'      => null,
            'chapters'      => [],
        ], true);

        echo '</div>';

        echo '<p><button type="button" class="button" data-tg-video-add hidden>' . esc_html__('Add another video', 'turgor-exam-engine') . '</button></p>';
    }

    /**
     * @param array{position:int, title:?string, source:string, attachment_id?:?int, poster:?string, duration:?int, chapters:array<int, array{title:string, start:int}>} $video
     * @param bool $tagged Whether the saved lesson text has this video's tag.
     */
    private static function renderRow(int $postId, int $index, array $video, bool $blank = false, bool $tagged = true): void
    {
        $name     = self::FIELD . '[' . $index . ']';
        $id       = 'tg-video-' . $index;
        $position = $video['position'];
        $tag      = '[' . LessonVideoTag::SHORTCODE . ' n="' . $position . '"]';

        echo '<fieldset class="tg-video-row" data-tg-video-row' . ($blank ? ' data-tg-video-blank' : '') . ' style="border:1px solid #dcdcde;border-radius:4px;padding:8px 12px;margin:12px 0">';
        echo '<legend style="padding:0 4px;font-weight:600">'
            . esc_html(sprintf(/* translators: %d: the video's number */ __('Video %d', 'turgor-exam-engine'), $position))
            . '</legend>';

        echo '<input type="hidden" name="' . esc_attr($name . '[position]') . '" value="' . esc_attr((string) $position) . '" data-tg-video-position>';
        echo '<input type="hidden" name="' . esc_attr($name . '[attachment_id]') . '" value="' . esc_attr((string) ($video['attachment_id'] ?? '')) . '" data-tg-video-attachment>';

        echo '<table class="form-table" role="presentation"><tbody>';

        echo '<tr><th scope="row">' . esc_html__('Tag', 'turgor-exam-engine') . '</th><td>';
        echo '<code data-tg-video-tag>' . esc_html($tag) . '</code>';
        // Shown by the script, which can reach the editor and clipboard.
        echo ' <button type="button" class="button button-small" data-tg-video-insert hidden>' . esc_html__('Insert into lesson', 'turgor-exam-engine') . '</button>';
        echo ' <button type="button" class="button button-small" data-tg-video-copy hidden>' . esc_html__('Copy', 'turgor-exam-engine') . '</button>';
        echo '<p class="description">' . esc_html__('Put this in the lesson text where the video should play: click in the text first, then Insert into lesson - or copy and paste it.', 'turgor-exam-engine') . '</p>';
        if (! $blank && ! $tagged) {
            echo '<p class="description">' . esc_html__('This tag is not in the lesson text yet, so this video plays above the lesson.', 'turgor-exam-engine') . '</p>';
        }
        echo '</td></tr>';

        echo '<tr><th scope="row"><label for="' . esc_attr($id . '-title') . '">' . esc_html__('Title', 'turgor-exam-engine') . '</label></th><td>';
        echo '<input type="text" class="large-text" id="' . esc_attr($id . '-title') . '" name="' . esc_attr($name . '[title]') . '" value="' . esc_attr((string) $video['title']) . '" maxlength="200">';
        echo '<p class="description">' . esc_html__('Optional. Shown above the video, such as the subtopic\'s name.', 'turgor-exam-engine') . '</p>';
        echo '</td></tr>';

        echo '<tr><th scope="row"><label for="' . esc_attr($id . '-source') . '">' . esc_html__('Video', 'turgor-exam-engine') . '</label></th><td>';
        echo '<input type="text" class="large-text code" id="' . esc_attr($id . '-source') . '" name="' . esc_attr($name . '[source]') . '" value="' . esc_attr($video['source']) . '" data-tg-video-source>';
        echo ' <button type="button" class="button" data-tg-video-pick="video">' . esc_html__('Choose video', 'turgor-exam-engine') . '</button>';
        echo '<p class="description">' . esc_html__(
            'An MP4 from the media library, the full URL of a video file, or a YouTube or Vimeo link. With Turgor Exam Engine Pro\'s video hosting, a path on your video CDN (such as /videos/lac_operon.mp4).',
            'turgor-exam-engine'
        ) . '</p>';
        $playable = $video['source'] !== '' ? LessonVideoUrls::playable($video['source'], $postId, $position) : null;
        $embed    = $playable !== null ? LessonVideoEmbed::parse($playable) : null;

        if ($video['source'] !== '' && $playable === null) {
            echo '<p class="description tg-video-warning" style="color:#b32d2e">' . esc_html__(
                'Students will not see this video: a CDN path plays only once video hosting is set up in Turgor Exam Engine Pro. Use a full URL, or choose the video from the media library.',
                'turgor-exam-engine'
            ) . '</p>';
        } elseif ($embed !== null) {
            echo '<p class="description tg-video-warning">' . esc_html(sprintf(
                /* translators: %1$s: YouTube or Vimeo */
                __('A %1$s video: it plays in %1$s\'s own player, which loads only when the student presses play. Anyone with the link can watch it there, so for a paid video use your own file or video hosting instead.', 'turgor-exam-engine'),
                LessonVideoEmbed::providerName($embed['provider'])
            )) . '</p>';
        } elseif ($playable !== null && $video['source'][0] !== '/' && ! LessonVideoEmbed::looksLikeFile($playable)) {
            echo '<p class="description tg-video-warning" style="color:#b32d2e">' . esc_html__(
                'This address does not end in .mp4 or another video file type. If it is a web page (a sharing link from Google Drive or Dropbox, say) rather than the file itself, students get a player that does not play. YouTube and Vimeo links work.',
                'turgor-exam-engine'
            ) . '</p>';
        }
        echo '</td></tr>';

        // What students get, without leaving the editor. preload="none":
        // nothing downloads until the editor presses play.
        if ($playable !== null) {
            echo '<tr><th scope="row">' . esc_html__('Preview', 'turgor-exam-engine') . '</th><td>';
            if ($embed !== null) {
                echo '<a href="' . esc_url(LessonVideoEmbed::watchUrl($embed)) . '" target="_blank" rel="noopener">' . esc_html(sprintf(
                    /* translators: %s: YouTube or Vimeo */
                    __('Open on %s', 'turgor-exam-engine'),
                    LessonVideoEmbed::providerName($embed['provider'])
                )) . '</a>';
            } else {
                echo '<video controls preload="none" style="max-width:360px;width:100%;background:#000"'
                    . ($video['poster'] !== null ? ' poster="' . esc_url($video['poster']) . '"' : '')
                    . ' src="' . esc_url($playable) . '"></video>';
            }
            echo '</td></tr>';
        }

        echo '<tr><th scope="row"><label for="' . esc_attr($id . '-poster') . '">' . esc_html__('Poster image', 'turgor-exam-engine') . '</label></th><td>';
        echo '<input type="url" class="large-text code" id="' . esc_attr($id . '-poster') . '" name="' . esc_attr($name . '[poster]') . '" value="' . esc_attr((string) $video['poster']) . '">';
        echo ' <button type="button" class="button" data-tg-video-pick="image">' . esc_html__('Choose image', 'turgor-exam-engine') . '</button>';
        echo '<p class="description">' . esc_html__('Shown until the student presses play.', 'turgor-exam-engine') . '</p>';
        echo '</td></tr>';

        echo '<tr><th scope="row"><label for="' . esc_attr($id . '-duration') . '">' . esc_html__('Length (seconds)', 'turgor-exam-engine') . '</label></th><td>';
        echo '<input type="number" min="0" step="1" class="small-text" id="' . esc_attr($id . '-duration') . '" name="' . esc_attr($name . '[duration]') . '" value="' . esc_attr($video['duration'] !== null ? (string) $video['duration'] : '') . '">';
        echo '<p class="description">' . esc_html__('Optional. Players read the real length from the file.', 'turgor-exam-engine') . '</p>';
        echo '</td></tr>';

        echo '<tr><th scope="row"><label for="' . esc_attr($id . '-chapters') . '">' . esc_html__('Chapters', 'turgor-exam-engine') . '</label></th><td>';
        echo '<textarea class="large-text code" rows="5" id="' . esc_attr($id . '-chapters') . '" name="' . esc_attr($name . '[chapters]') . '" placeholder="0:00 Introduction&#10;0:36 Negative regulation&#10;1:54 Exam summary">' . esc_textarea(LessonVideos::formatChapters($video['chapters'])) . '</textarea>';
        echo '<p class="description">' . esc_html__(
            'Optional. One per line: a start time, then the title. The video pipeline\'s .chapters.json file can also be pasted here as it is.',
            'turgor-exam-engine'
        ) . '</p>';
        echo '</td></tr>';

        /**
         * Extra rows for this video's table, drawn by an add-on (Turgor Exam
         * Engine Pro's captions). Field names must start with $name so the
         * "Add another video" script renumbers them.
         *
         * @param int    $postId   The lesson.
         * @param int    $position The video's number.
         * @param string $name     e.g. turgee_videos[0]
         * @param string $id       e.g. tg-video-0
         */
        do_action('turgee_lesson_video_box_rows', $postId, $position, $name, $id);

        echo '</tbody></table>';
        echo '</fieldset>';
    }

    /** Every guard repeated - see CourseBuilder::save. */
    public static function save(int $postId, WP_Post $post): void
    {
        if (BuilderRequest::isAutosave() || wp_is_post_revision($postId)) {
            return;
        }

        if (! in_array($post->post_type, Types::steps(), true)) {
            return;
        }

        if (! current_user_can('edit_post', $postId)) {
            return;
        }

        $nonce = isset($_POST[self::NONCE]) ? sanitize_key($_POST[self::NONCE]) : '';

        if ($nonce === '' || wp_verify_nonce($nonce, self::NONCE) === false) {
            return;
        }

        // ABSENT IS NOT EMPTY: a save that did not draw this box must not
        // remove the videos.
        if (! isset($_POST['turgee_video_present'])) {
            return;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitised below
        $rows   = isset($_POST[self::FIELD]) && is_array($_POST[self::FIELD]) ? wp_unslash($_POST[self::FIELD]) : [];
        $videos = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $source = self::cleanSource((string) ($row['source'] ?? ''));

            if ($source === '') {
                continue;
            }

            $poster   = esc_url_raw((string) ($row['poster'] ?? ''));
            $duration = isset($row['duration']) && $row['duration'] !== '' ? absint($row['duration']) : null;

            $videos[] = [
                'position'      => absint($row['position'] ?? 0),
                'title'         => sanitize_text_field((string) ($row['title'] ?? '')),
                'source'        => $source,
                // Checked against the source in LessonVideos::save().
                'attachment_id' => absint($row['attachment_id'] ?? 0),
                'poster'   => $poster !== '' ? $poster : null,
                'duration' => $duration,
                'chapters' => LessonVideos::parseChapters(sanitize_textarea_field((string) ($row['chapters'] ?? ''))),
            ];
        }

        LessonVideos::save($postId, $videos);

        /**
         * After the videos are saved, with the submitted rows as typed
         * (unslashed, NOT sanitised - the add-on must). Nonce and capability
         * are already checked.
         *
         * @param int   $postId
         * @param array $rows
         */
        do_action('turgee_lesson_videos_saved', $postId, $rows);
    }

    /**
     * A CDN path stays a path; anything else must be an http(s) URL.
     */
    private static function cleanSource(string $source): string
    {
        $source = trim($source);

        if ($source === '') {
            return '';
        }

        if ($source[0] === '/') {
            // The path alone - no query string, no fragment, since a CDN
            // signature is computed over the path - stored URL-encoded, so
            // "lac operon.mp4" is kept as lac%20operon.mp4 rather than
            // mangled.
            $path = (string) strtok($source, '?#');
            $path = implode('/', array_map(static fn (string $s): string => rawurlencode(rawurldecode($s)), explode('/', $path)));

            return trim($path, '/') === '' ? '' : $path;
        }

        return esc_url_raw($source, ['http', 'https']);
    }
}
