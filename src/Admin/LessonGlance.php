<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\Drip;
use Turgor\LMS\Content\LessonComments;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Read\LessonVideoReader;
use Turgor\LMS\Write\Assignments;
use WP_Post;

/**
 * A short list at the top of a lesson's sidebar: what this lesson has switched
 * on. Release, assignment, videos and discussion each live in their own box, so
 * until now the only way to know a lesson was held back or set as an assignment
 * was to open every box.
 *
 * It reads what is saved, so it is as current as the last Update.
 */
final class LessonGlance
{
    public static function boot(): void
    {
        $names = Types::names();

        foreach ([$names['lesson'], $names['topic']] as $type) {
            add_action('add_meta_boxes_' . $type, [self::class, 'addMetaBox']);
        }
    }

    public static function addMetaBox(WP_Post $post): void
    {
        add_meta_box(
            'turgee-glance',
            __('This lesson', 'turgor-exam-engine'),
            [self::class, 'render'],
            $post->post_type,
            'side',
            'high'
        );
    }

    /**
     * @return list<array{0:string, 1:string, 2:bool}> Label, state, whether it is switched on.
     */
    public static function rows(int $postId): array
    {
        $rules = Drip::rules($postId);

        if ($rules['days'] !== null) {
            /* translators: %d: number of days */
            $release = sprintf(_n('Opens %d day after a student joins', 'Opens %d days after a student joins', $rules['days'], 'turgor-exam-engine'), $rules['days']);
        } elseif ($rules['date'] !== null) {
            $release = __('Opens on a set date', 'turgor-exam-engine');
        } else {
            $release = __('Opens straight away', 'turgor-exam-engine');
        }

        $videos = count(LessonVideoReader::stored($postId));

        return [
            [__('Release', 'turgor-exam-engine'), $release, $rules['days'] !== null || $rules['date'] !== null],
            [
                __('Assignment', 'turgor-exam-engine'),
                Assignments::enabled($postId) ? __('Students write an answer', 'turgor-exam-engine') : __('Off', 'turgor-exam-engine'),
                Assignments::enabled($postId),
            ],
            [
                __('Videos', 'turgor-exam-engine'),
                /* translators: %d: number of videos */
                $videos > 0 ? sprintf(_n('%d video', '%d videos', $videos, 'turgor-exam-engine'), $videos) : __('None', 'turgor-exam-engine'),
                $videos > 0,
            ],
            [
                __('Discussion', 'turgor-exam-engine'),
                LessonComments::enabled() ? __('Students can comment', 'turgor-exam-engine') : __('Off (turn on under Settings)', 'turgor-exam-engine'),
                LessonComments::enabled(),
            ],
        ];
    }

    public static function render(WP_Post $post): void
    {
        echo '<ul class="tg-glance" style="margin:0 0 .5em;padding:0;list-style:none">';

        foreach (self::rows((int) $post->ID) as [$label, $state, $on]) {
            printf(
                '<li style="margin:0 0 .4em;color:%s"><strong style="display:inline-block;min-width:5.5em">%s</strong> %s</li>',
                $on ? '#1d2327' : '#646970',
                esc_html($label),
                esc_html($state)
            );
        }

        echo '</ul>';
        echo '<p class="description">' . esc_html__('Write the lesson itself in the editor. These boxes below add to it.', 'turgor-exam-engine') . '</p>';
    }
}
