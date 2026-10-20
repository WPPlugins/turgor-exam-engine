<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Throwable;
use Turgor\LMS\Access\Capabilities;
use Turgor\LMS\Assets;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Read\LessonSampleReader;
use Turgor\LMS\Render\Kses;
use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Write\CourseAccessSetting;
use Turgor\LMS\Write\CourseTree;
use Turgor\LMS\Write\LessonSamples;
use WP_Post;

/**
 * The course builder: the whole shape of a course on one screen.
 *
 * Sections, the lessons in them, each lesson's topics, and the quizzes under
 * either - added, reordered, indented and removed in one list, saved with the
 * course.
 *
 * A METABOX, NOT AN APPLICATION
 *
 * LearnDash's builder is an AJAX application: every add, remove and reorder is
 * its own request against a jQuery UI sortable, writing back into a serialized
 * post meta. That is a lot of moving parts for "put these steps in this
 * order", and it has the failure mode every autosaving editor has - there is
 * no moment where you decided, so there is no moment you can decline.
 *
 * This posts with the course. The tree you are looking at is the tree that
 * saves, and Cancel is the browser's back button.
 *
 * WHAT SURVIVES THE SCRIPT FAILING
 *
 * The earlier version of this box claimed to work with JavaScript off. That
 * was half true, and the half that matters is not the half it sounded like:
 * dragging, indenting and adding a topic all need the script. What does not
 * need it is the tree SURVIVING - every row carries hidden inputs, so a save
 * from a screen where the script failed to load writes back exactly what was
 * there. A broken enhancement leaves the course alone rather than flattening
 * it, and that is the property worth having. Adding one lesson still works
 * without the script, because the picker posts its own value.
 *
 * IT DOES NOT CREATE CONTENT
 *
 * src/ never calls wp_insert_post - a static test enforces it, because the
 * Android app caches step IDs and a mutated post invalidates every offline
 * download. WordPress's own editor creates a lesson; this arranges the ones
 * that exist. A builder that also created content would be a second, worse
 * post editor.
 *
 * Sections are the exception, and only because they are not posts: a heading
 * is a row in turgee_sections, so it is created, named and removed here.
 *
 * FREE SAMPLES ARE A LESSON ROW'S OWN FIELDS, NOT THE TREE'S
 *
 * the site owner: "course/lessons should have option to make it sample with option to
 * make it view without login and enroll or after login and enroll." Each
 * lesson row carries its own "Free sample" checkbox and a login-required
 * choice, written to turgee_lesson_samples - a table of its own, not new columns
 * on turgee_course_structure, because that table gets replaced wholesale by the
 * LearnDash importer (see the schema docblock). Saving them piggybacks on
 * the SAME turgee_tree[key][...] fields every other row field already uses -
 * TreeRequest::node() reads only the four keys it knows and ignores the
 * rest, so this needed no change there. CourseAccess::userCanReadStep() is
 * what actually enforces it; this screen only ever writes the rule.
 */
final class CourseBuilder
{
    public const NONCE = 'turgee_course_builder';

    /** Where a save's complaints wait for the redirect that shows them. */
    public const NOTICE = 'turgee_course_builder_notice_';

    /** Node types offered in the pickers; each is a Content\Types kind. */
    private const PICKERS = ['lesson', 'topic', 'quiz'];

    public static function boot(): void
    {
        // The generic hooks, not add_meta_boxes_{type}: the course type is
        // only known once Content\Types has decided, after this boots.
        add_action('add_meta_boxes', [self::class, 'addMetaBox']);
        add_action('save_post', [self::class, 'save'], 10, 2);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('admin_notices', [self::class, 'notice']);
    }

    public static function addMetaBox(string $postType = ''): void
    {
        if ($postType !== '' && $postType !== Types::course()) {
            return;
        }

        add_meta_box(
            'turgee-course-builder',
            __('Course content', 'turgor-exam-engine'),
            [self::class, 'render'],
            Types::course(),
            'normal',
            'high'
        );

        // A SIDE METABOX IS STILL INSIDE THE POST FORM, which is the only
        // reason this works: the library and the tree are one form, so a row
        // the library creates posts with the course like any other.
        add_meta_box(
            'turgee-course-library',
            __('Add content', 'turgor-exam-engine'),
            [self::class, 'renderLibrary'],
            Types::course(),
            'side',
            'default'
        );

        add_meta_box(
            'turgee-course-access',
            __('Access &amp; pricing', 'turgor-exam-engine'),
            [self::class, 'renderAccess'],
            Types::course(),
            'side',
            'default'
        );
    }

    public static function enqueue(string $hook): void
    {
        if (! in_array($hook, ['post.php', 'post-new.php'], true)) {
            return;
        }

        if (get_post_type() !== Types::course()) {
            return;
        }

        $base = Assets::url();

        // Versioned by file time, not by TURGEE_VERSION - see Assets. A frozen
        // version string is why this builder once shipped as a bare numbered
        // list: new markup, three-versions-old stylesheet, nothing saying so.
        wp_enqueue_style('turgee-course-builder', $base . 'course-builder.css', [], Assets::version('course-builder.css'));
        wp_enqueue_script('turgee-course-builder', $base . 'course-builder.js', [], Assets::version('course-builder.js'), true);

        // Labels for the rows the script builds. They travel with the script
        // rather than being written into it, so a row added by JavaScript
        // reads the same as one rendered by PHP, in whatever language the
        // admin is in.
        wp_localize_script('turgee-course-builder', 'turgeeBuilderL10n', self::labels());

        self::enqueuePaneOpener();
        self::enqueueGuard();
    }

    /**
     * The "leave without saving?" warning, shared with QuizBuilder.
     */
    public static function enqueueGuard(): void
    {
        wp_enqueue_script('turgee-builder-guard', Assets::url() . 'builder-guard.js', [], Assets::version('builder-guard.js'), true);
    }

    /**
     * In the block editor, the builders live in its meta box pane; see
     * assets/builder-pane.js. Shared with QuizBuilder.
     */
    public static function enqueuePaneOpener(): void
    {
        $post = get_post();

        if ($post === null || ! use_block_editor_for_post($post)) {
            return;
        }

        wp_enqueue_script(
            'turgee-builder-pane',
            Assets::url() . 'builder-pane.js',
            ['wp-data', 'wp-preferences', 'wp-dom-ready'],
            Assets::version('builder-pane.js'),
            true
        );
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            'remove'      => __('Remove from this course', 'turgor-exam-engine'),
            'chooseLessonFirst' => __('Choose a lesson from the list first, or create a new one under Add content.', 'turgor-exam-engine'),
            'newLesson'   => __('Title of a new lesson', 'turgor-exam-engine'),
            'newTopic'    => __('Title of a new sub-lesson', 'turgor-exam-engine'),
            'newQuiz'     => __('Title of a new quiz', 'turgor-exam-engine'),
            'typeTitle'   => __('Type a title first.', 'turgor-exam-engine'),
            'creating'    => __('Creating…', 'turgor-exam-engine'),
            'created'     => __('Created and added - write its content with Edit.', 'turgor-exam-engine'),
            'createFailed' => __('Could not create it. Reload the page and try again.', 'turgor-exam-engine'),
            'edit'        => __('Edit', 'turgor-exam-engine'),
            'editNewTab'  => __('Edit (opens in a new tab)', 'turgor-exam-engine'),
            'dropNeedsLesson' => __('A sub-lesson goes inside a lesson. Drop it on or under a lesson.', 'turgor-exam-engine'),
            'dropNotHere'     => __('It cannot go there.', 'turgor-exam-engine'),
            'ajaxUrl'     => admin_url('admin-ajax.php'),
            'createNonce' => wp_create_nonce(QuickCreate::ACTION),
            'indent'      => __('Move in one level', 'turgor-exam-engine'),
            'outdent'     => __('Move out one level', 'turgor-exam-engine'),
            'up'          => __('Move up', 'turgor-exam-engine'),
            'down'        => __('Move down', 'turgor-exam-engine'),
            'collapse'    => __('Collapse this lesson', 'turgor-exam-engine'),
            'addTopic'    => __('Sub-lesson', 'turgor-exam-engine'),
            'addQuiz'     => __('Quiz', 'turgor-exam-engine'),
            'addLesson'   => __('Lesson', 'turgor-exam-engine'),
            'addGroup'    => __('Topic', 'turgor-exam-engine'),
            'sectionTip'  => __('Section title', 'turgor-exam-engine'),
            'groupTip'    => __('Topic title', 'turgor-exam-engine'),
            'expandAll'   => __('Expand all', 'turgor-exam-engine'),
            'collapseAll' => __('Collapse all', 'turgor-exam-engine'),
            'empty'       => __('Empty', 'turgor-exam-engine'),
            'stepInside'  => __('1 step inside', 'turgor-exam-engine'),
            /* translators: %d: how many lessons/topics/quizzes the section or lesson contains */
            'stepsInside' => __('%d steps inside', 'turgor-exam-engine'),
            'lesson'      => __('Lesson', 'turgor-exam-engine'),
            'topic'       => __('Sub-lesson', 'turgor-exam-engine'),
            'group'       => __('Topic', 'turgor-exam-engine'),
            'quiz'        => __('Quiz', 'turgor-exam-engine'),
            'section'     => __('Section', 'turgor-exam-engine'),
            'lessons'     => __('lessons', 'turgor-exam-engine'),
            'topics'      => __('sub-lessons', 'turgor-exam-engine'),
            'groups'      => __('topics', 'turgor-exam-engine'),
            'quizzes'     => __('quizzes', 'turgor-exam-engine'),
            'sections'    => __('sections', 'turgor-exam-engine'),
            'endOfCourse' => __('the end of the course', 'turgor-exam-engine'),
            'courseQuizHint' => __('To add a quiz to the course itself, click the selected row again to clear it, or use "Add quiz to course".', 'turgor-exam-engine'),
            /* translators: %s: titles of quizzes already placed directly in the course */
            'alreadyInCourse' => __('Already in the course, skipped: %s', 'turgor-exam-engine'),
            /* translators: %s: the name of the lesson or section this item will sit inside */
            'inside'      => __('inside %s', 'turgor-exam-engine'),
            /* translators: %s: the name of the item this one will be placed after */
            'afterItem'   => __('after %s', 'turgor-exam-engine'),
            'needLesson'  => __('Select a lesson in the course first.', 'turgor-exam-engine'),
            'nonePicked'  => __('Tick something to add.', 'turgor-exam-engine'),
            'inCourse'    => __('in this course', 'turgor-exam-engine'),
            /* translators: %s: the title of the question that was already in the lesson */
            'alreadyIn'   => __('Already in that lesson, skipped: %s', 'turgor-exam-engine'),
            /* translators: %d: how many questions were added */
            'added'       => __('Added %d.', 'turgor-exam-engine'),
            'letters'     => [
                'section' => self::badgeLetter('section'),
                'group'   => self::badgeLetter('group'),
                'lesson'  => self::badgeLetter('lesson'),
                'topic'   => self::badgeLetter('topic'),
                'quiz'    => self::badgeLetter('quiz'),
            ],
        ];
    }

    public static function render(WP_Post $post): void
    {
        $courseId = (int) $post->ID;

        wp_nonce_field(self::NONCE, self::NONCE);

        $nodes = CourseTree::read($courseId);

        // One query for every title on the screen instead of one per row.
        self::primePostCache($nodes);

        $lessonIds = self::lessonIdsIn($nodes);
        $shared    = self::sharedLessons($courseId, $lessonIds);
        $children  = self::childCounts($nodes);
        $samples   = LessonSampleReader::forCourse($courseId);

        echo '<div class="tg-builder">';

        self::renderHeader($nodes);

        echo '<p class="tg-builder__how">'
            . esc_html__('Click a row to choose where new items go. Drag a row up or down to move it, left or right to change its level. Add items from the Add content panel in the sidebar: drag them in, or tick them and press Add selected.', 'turgor-exam-engine')
            . '</p>';

        self::renderStructureButtons();

        echo '<ol class="tg-builder__tree" data-tg-tree>';

        foreach ($nodes as $index => $node) {
            echo wp_kses(self::row('r' . $index, $node, $shared, $children, $samples), Kses::allowed());
        }

        echo '</ol>';

        // Always rendered, hidden when it does not apply, so removing the last
        // row with JavaScript can reveal it. Rendering it only when the course
        // starts empty would leave an editor who removed everything staring at
        // a blank box with no idea whether it saved.
        printf(
            '<p class="tg-builder__empty"%s>%s</p>',
            $nodes === [] ? '' : ' hidden',
            esc_html__(
                'Nothing in this course yet. Add a lesson below - students cannot enter a course with no lessons.',
                'turgor-exam-engine'
            )
        );

        self::renderSampleAllControl($lessonIds);
        self::renderToolbar($lessonIds);
        self::renderFootnotes($courseId);

        echo '</div>';
    }

    /**
     * The line above the tree: what this course actually contains.
     *
     * LearnDash says "14 steps in this Course" here. One number, and it is the
     * one that hides the thing an editor needs: 24 lessons and 34 quizzes is
     * 58 steps, the progress bar divides by the second, and a course that
     * reads "58 steps" tells you nothing about which half is missing. This
     * breaks it down by type.
     *
     * @param list<array{type:string,id:int,title:string,depth:int}> $nodes
     */
    private static function renderHeader(array $nodes): void
    {
        echo '<div class="tg-builder__head">';

        printf(
            '<span class="tg-builder__tally" data-tg-tally>%s</span>',
            esc_html(self::tally($nodes))
        );

        echo '<span class="tg-builder__tools">';

        // A course here runs to thirty-three steps and the titles are long and
        // similar - "DNA Replication: Enzymology and Initiation" against "DNA
        // Replication: Elongation, Termination and Regulation". Finding one to
        // move is the slow part, and no builder I have seen offers this.
        printf(
            '<label class="screen-reader-text" for="tg-filter">%1$s</label>'
            . '<input type="search" id="tg-filter" class="tg-builder__filter" '
            . 'placeholder="%1$s" data-tg-filter>',
            esc_attr__('Filter steps…', 'turgor-exam-engine')
        );

        printf(
            '<button type="button" class="button button-small" data-tg-expand-all>%s</button>',
            esc_html__('Expand all', 'turgor-exam-engine')
        );

        echo '</span></div>';
    }

    /**
     * "3 sections · 24 lessons · 3 topics · 34 quizzes".
     *
     * @param list<array{type:string,id:int,title:string,depth:int}> $nodes
     */
    public static function tally(array $nodes): string
    {
        $counts = ['section' => 0, 'group' => 0, 'lesson' => 0, 'topic' => 0, 'quiz' => 0];

        foreach ($nodes as $node) {
            if (isset($counts[$node['type']])) {
                $counts[$node['type']]++;
            }
        }

        $parts = [];

        foreach ($counts as $type => $count) {
            if ($count > 0) {
                $parts[] = $count . ' ' . self::kindLabel($type, $count);
            }
        }

        return $parts === []
            ? __('Empty', 'turgor-exam-engine')
            : implode(' · ', $parts);
    }

    /**
     * How many topics and quizzes hang off each lesson.
     *
     * Counted from the node list rather than queried: the list is already the
     * answer, and a query here would be a second opinion that can disagree
     * with what the screen is about to draw.
     *
     * @param list<array{type:string,id:int,title:string,depth:int}> $nodes
     * @return array<int, int>
     */
    public static function childCounts(array $nodes): array
    {
        $counts   = [];
        $lessonId = 0;

        foreach ($nodes as $node) {
            if ($node['type'] === 'lesson') {
                $lessonId          = $node['id'];
                $lessonDepth       = $node['depth'];
                $counts[$lessonId] = 0;
                continue;
            }

            if ($node['type'] === 'section' || $node['type'] === 'group') {
                $lessonId = 0;
                continue;
            }

            // A quiz back out at the course, section or topic level is not
            // the lesson's.
            if ($node['type'] === 'quiz' && $lessonId > 0 && $node['depth'] <= ($lessonDepth ?? 0)) {
                $lessonId = 0;
                continue;
            }

            if ($lessonId > 0) {
                $counts[$lessonId]++;
            }
        }

        return $counts;
    }

    /**
     * One row of the tree.
     *
     * EVERY ROW CARRIES ITS OWN FIELDS, under a key that does not change when
     * the row moves. See TreeRequest for why the order is a separate array
     * rather than an index inside the name.
     *
     * @param array{type:string,id:int,title:string,depth:int} $node
     * @param array<int, string[]> $shared Lesson ID => other course titles.
     * @param array<int, int> $children Lesson ID => how many steps hang off it.
     * @param array<int, array{requires_login:bool}> $samples Lesson ID => its free-sample rule, if any.
     */
    private static function row(string $key, array $node, array $shared = [], array $children = [], array $samples = []): string
    {
        $type  = (string) $node['type'];
        $id    = (int) $node['id'];
        $depth = (int) $node['depth'];

        $html = sprintf(
            '<li class="tg-row tg-row--%1$s" data-tg-row data-type="%1$s" '
            . 'data-id="%2$d" data-key="%3$s" data-depth="%4$d" data-children="%5$d" '
            . 'style="--tg-depth:%4$d">',
            esc_attr($type),
            $id,
            esc_attr($key),
            $depth,
            $type === 'lesson' ? (int) ($children[$id] ?? 0) : 0
        );

        // The grip is a hint, not the control - the whole row is draggable, so
        // an editor who grabs the title still gets what they expected.
        $html .= '<span class="tg-row__grip" aria-hidden="true"></span>';

        // Rendered for every lesson, hidden by CSS when it has nothing under
        // it. Rendering it conditionally would shift the title left and right
        // as topics are added, and a column that moves is harder to scan than
        // one with an occasional gap.
        if ($type === 'lesson') {
            $html .= sprintf(
                '<button type="button" class="tg-row__toggle" data-tg-toggle aria-expanded="true">'
                . '<span class="screen-reader-text">%s</span></button>',
                esc_html__('Collapse this lesson', 'turgor-exam-engine')
            );
        }

        $html .= sprintf(
            '<span class="tg-row__badge" title="%s"><span aria-hidden="true">%s</span>'
            . '<span class="screen-reader-text">%s</span></span>',
            esc_attr(self::typeName($type)),
            esc_html(self::badgeLetter($type)),
            esc_html(self::typeName($type))
        );

        $html .= '<span class="tg-row__main">';

        $html .= $type === 'section' || $type === 'group'
            ? self::sectionName($key, $node)
            : self::stepName($type, $id, $shared);

        if ($type === 'lesson' && ($children[$id] ?? 0) > 0) {
            $html .= sprintf(
                '<span class="tg-row__count" data-tg-count>%s</span>',
                esc_html(sprintf(
                    /* translators: %d: how many sub-lessons and quizzes hang off a lesson */
                    _n('%d step inside', '%d steps inside', (int) $children[$id], 'turgor-exam-engine'),
                    (int) $children[$id]
                ))
            );
        }

        $html .= '</span>';

        if ($type === 'lesson') {
            $html .= self::sampleControls($key, $samples[$id] ?? null);
        }

        $html .= '<span class="tg-row__actions">' . self::buttons($type) . '</span>';

        $html .= sprintf(
            '<input type="hidden" name="%1$s[]" value="%2$s">'
            . '<input type="hidden" name="%3$s[%2$s][type]" value="%4$s">'
            . '<input type="hidden" name="%3$s[%2$s][id]" value="%5$d">'
            . '<input type="hidden" name="%3$s[%2$s][depth]" value="%6$d" data-tg-depth>',
            esc_attr(TreeRequest::ORDER),
            esc_attr($key),
            esc_attr(TreeRequest::FIELD),
            esc_attr($type),
            $id,
            $depth
        );

        return $html . '</li>';
    }

    /**
     * A lesson row's own "Free sample" checkbox and its login-required
     * choice - posted under the SAME turgee_tree[key][...] fields as the row's
     * type/id/depth, which TreeRequest::node() already ignores anything it
     * does not recognise from, so this needed no change there.
     *
     * @param array{requires_login:bool}|null $sample Null when this lesson is not currently a sample.
     */
    private static function sampleControls(string $key, ?array $sample): string
    {
        $field = esc_attr(TreeRequest::FIELD) . '[' . esc_attr($key) . ']';

        $html = sprintf(
            '<label class="tg-row__sample"><input type="checkbox" name="%s[is_sample]" value="1"%s data-tg-sample-toggle> %s</label>',
            $field,
            $sample !== null ? ' checked' : '',
            esc_html__('Free sample', 'turgor-exam-engine')
        );

        $html .= sprintf(
            '<select class="tg-row__sample-mode" name="%s[requires_login]" data-tg-sample-mode%s>'
            . '<option value="0"%s>%s</option>'
            . '<option value="1"%s>%s</option>'
            . '</select>',
            $field,
            $sample === null ? ' hidden' : '',
            $sample !== null && ! $sample['requires_login'] ? ' selected' : '',
            esc_html__('Anyone, no login needed', 'turgor-exam-engine'),
            $sample !== null && $sample['requires_login'] ? ' selected' : '',
            esc_html__('Signed in, not enrolled', 'turgor-exam-engine')
        );

        return $html;
    }

    /**
     * A section heading is edited in place, because it is only a title.
     *
     * @param array{type:string,id:int,title:string,depth:int} $node
     */
    private static function sectionName(string $key, array $node): string
    {
        return sprintf(
            '<label class="screen-reader-text" for="tg-section-%1$s">%2$s</label>'
            . '<input type="text" id="tg-section-%1$s" class="tg-row__section-title" '
            . 'name="%3$s[%1$s][title]" value="%4$s" placeholder="%2$s">',
            esc_attr($key),
            $node['type'] === 'group' ? esc_attr__('Topic title', 'turgor-exam-engine') : esc_attr__('Section title', 'turgor-exam-engine'),
            esc_attr(TreeRequest::FIELD),
            esc_attr((string) $node['title'])
        );
    }

    /**
     * A lesson, topic or quiz: its title, a link to edit it, and any warning.
     *
     * @param array<int, string[]> $shared
     */
    private static function stepName(string $type, int $id, array $shared): string
    {
        $post = get_post($id);

        if (! $post instanceof WP_Post) {
            // A row pointing at a post that no longer exists. Shown rather
            // than skipped - a step nobody can see is a step nobody can
            // remove - and said plainly, because saving will drop it.
            return sprintf(
                '<span class="tg-row__title tg-row__title--missing">%s</span>',
                esc_html(sprintf(
                    /* translators: %d: post ID of a step that has been deleted */
                    __('(deleted #%d - saving will remove this)', 'turgor-exam-engine'),
                    $id
                ))
            );
        }

        // Both open the editor in a NEW TAB: leaving this screen would lose
        // whatever has been rearranged since the last save.
        $html = sprintf(
            '<a class="tg-row__title" href="%1$s" target="_blank" rel="noopener">%2$s</a>'
            . '<a class="tg-row__edit" href="%1$s" target="_blank" rel="noopener" aria-label="%4$s">%3$s</a>',
            esc_url((string) get_edit_post_link($id)),
            esc_html(self::titleOf($id, (string) $post->post_title, $type)),
            esc_html__('Edit', 'turgor-exam-engine'),
            esc_attr__('Edit (opens in a new tab)', 'turgor-exam-engine')
        );

        if ($post->post_status !== 'publish') {
            $html .= sprintf(
                '<span class="tg-row__status">%s</span>',
                esc_html($post->post_status)
            );
        }

        // A LESSON'S TOPICS ARE THE LESSON'S. turgee_lesson_structure has no
        // course column, so a lesson in two courses has one set of topics and
        // editing them here changes both. That is worth a sentence on the row
        // rather than a support ticket later.
        if ($type === 'lesson' && ($shared[$id] ?? []) !== []) {
            $html .= sprintf(
                '<span class="tg-row__warning">%s</span>',
                esc_html(sprintf(
                    /* translators: %s: comma-separated list of course titles */
                    __('Also in %s - its sub-lessons and quizzes are shared.', 'turgor-exam-engine'),
                    implode(', ', $shared[$id])
                ))
            );
        }

        return $html . '</span>';
    }

    /**
     * The controls a row gets, which is a function of what it is.
     *
     * A topic has no indent control: it sits under its lesson and the schema
     * has nowhere else to put it. A quiz has one, because lesson-level and
     * topic-level quizzes are genuinely different places - QuizReader answers
     * "which quizzes belong to this step" from parent_id.
     */
    private static function buttons(string $type): string
    {
        // MOVE UP AND DOWN ON EVERY ROW, and this is the one place the builder
        // is unambiguously better than LearnDash's rather than merely
        // different. LearnDash reorders by drag alone: no keyboard path, and
        // nothing usable on a touch screen for a course with thirty steps.
        $html = self::icon('data-tg-up', __('Move up', 'turgor-exam-engine'), '&uarr;')
            . self::icon('data-tg-down', __('Move down', 'turgor-exam-engine'), '&darr;');

        if ($type === 'lesson' || $type === 'quiz' || $type === 'group') {
            $html .= self::icon('data-tg-outdent', __('Move out one level', 'turgor-exam-engine'), '&larr;')
                . self::icon('data-tg-indent', __('Move in one level', 'turgor-exam-engine'), '&rarr;');
        }

        if ($type === 'lesson') {
            $html .= self::addButton('topic', __('Sub-lesson', 'turgor-exam-engine'))
                . self::addButton('quiz', __('Quiz', 'turgor-exam-engine'));
        }

        // A section takes topics, lessons and quizzes; a topic takes lessons
        // and quizzes. Each + puts the new item INSIDE this row.
        if ($type === 'section') {
            $html .= self::addButton('group', __('Topic', 'turgor-exam-engine'));
        }

        if ($type === 'section' || $type === 'group') {
            $html .= self::addButton('lesson', __('Lesson', 'turgor-exam-engine'));
        }

        if ($type === 'topic' || $type === 'section' || $type === 'group') {
            $html .= self::addButton('quiz', __('Quiz', 'turgor-exam-engine'));
        }

        return $html . sprintf(
            '<button type="button" class="tg-row__act tg-row__act--danger" data-tg-remove title="%1$s">'
            . '<span class="screen-reader-text">%1$s</span>&times;</button>',
            esc_attr__('Remove from this course', 'turgor-exam-engine')
        );
    }

    /**
     * An icon button that a screen reader can still read.
     *
     * The glyph is aria-hidden and the real label is text, because an arrow on
     * its own is not a name - and this row has four arrows on it.
     */
    private static function icon(string $attribute, string $label, string $glyph): string
    {
        return sprintf(
            '<button type="button" class="tg-row__act" %1$s title="%2$s">'
            . '<span class="screen-reader-text">%2$s</span>'
            . '<span aria-hidden="true">%3$s</span></button>',
            $attribute,
            esc_attr($label),
            $glyph // phpcs:ignore WordPress.Security.EscapeOutput -- literal entity
        );
    }

    private static function addButton(string $type, string $label): string
    {
        return sprintf(
            '<button type="button" class="tg-row__act tg-row__act--add" data-tg-add-child="%s">'
            . '<span aria-hidden="true">+</span> %s</button>',
            esc_attr($type),
            esc_html($label)
        );
    }

    /**
     * The library: everything on the site that can go into a course.
     *
     * WHAT LEARNDASH DOES, AND WHERE THIS DIFFERS
     *
     * LearnDash puts a "Lessons" box in the sidebar with a search field and a
     * "Recent" list, one checkbox at a time, and expects topics and quizzes to
     * be dragged from it into the right place in the tree. That is the part of
     * their screen worth taking. The parts worth changing:
     *
     *   - THREE TABS, ONE PANEL. Lessons, topics and quizzes are the same
     *     question asked three times, and three separate metaboxes push the
     *     Publish button off the bottom of the screen.
     *
     *   - MULTI-SELECT. Tick six quizzes and add them in one go. Adding a
     *     lesson's six quizzes is six trips to the sidebar there and one
     *     button here.
     *
     *   - IT SAYS WHERE THE THING WILL LAND. A topic has to go inside a
     *     lesson. Dragging is one way to say which, and it is the way that
     *     does not work from a keyboard and is painful on a touch screen. Here
     *     you select a row in the tree and the panel says, in words, what you
     *     are adding to.
     *
     *   - IT SAYS WHAT IS ALREADY IN. A lesson already in this course cannot
     *     go in twice - turgee_course_structure is unique on it - so the row says
     *     so rather than letting the save quietly drop it.
     *
     * EVERY ITEM IS RENDERED, AND FILTERED IN THE BROWSER
     *
     * 194 lessons and a few hundred quizzes is a list a browser filters
     * instantly, and rendering it costs one query per type on a screen that
     * already runs dozens. The question bank is where this would be the wrong
     * choice - 26,937 rows - and the quiz builder searches over the wire for
     * exactly that reason. A measurement, not a house style.
     *
     * NONE OF IT POSTS. The checkboxes carry no name attribute: this panel
     * builds rows in the tree, and the tree is what saves. Without JavaScript
     * it does nothing at all, which is why the lesson picker under the tree
     * stays where it is.
     */
    public static function renderLibrary(WP_Post $post): void
    {
        $inCourse = self::lessonIdsIn(CourseTree::read((int) $post->ID));

        echo '<div class="tg-side" data-tg-side>';

        printf(
            '<p class="tg-side__target"><span class="tg-side__target-label">%s</span> '
            . '<strong data-tg-target></strong></p>',
            esc_html__('Adding to:', 'turgor-exam-engine')
        );

        echo '<div class="tg-side__tabs" role="tablist">';

        foreach (self::PICKERS as $type) {
            printf(
                '<button type="button" class="tg-side__tab" role="tab" data-tg-tab="%s" '
                . 'aria-selected="%s">%s</button>',
                esc_attr($type),
                $type === 'lesson' ? 'true' : 'false',
                esc_html(self::kindLabel($type, 2))
            );
        }

        echo '</div>';

        printf(
            '<label class="screen-reader-text" for="tg-side-search">%1$s</label>'
            . '<input type="search" id="tg-side-search" class="tg-side__search" '
            . 'placeholder="%1$s" data-tg-side-search>',
            esc_attr__('Search…', 'turgor-exam-engine')
        );

        // Create by title: the new post is made, ticked in its list and
        // added through the same "where does this go" logic as a picked one.
        printf(
            '<p class="tg-side__create">'
            . '<label class="screen-reader-text" for="tg-side-new">%1$s</label>'
            . '<input type="text" id="tg-side-new" class="tg-side__new" placeholder="%1$s" data-tg-side-new> '
            . '<button type="button" class="button" data-tg-side-create>%2$s</button></p>',
            esc_attr__('Title of a new lesson', 'turgor-exam-engine'),
            esc_html__('Create and add', 'turgor-exam-engine')
        );

        foreach (self::PICKERS as $type) {
            self::renderLibraryList($type, $inCourse);
        }

        printf(
            '<p class="tg-side__foot">'
            . '<button type="button" class="button button-primary" data-tg-side-add disabled>%s</button>'
            . '<span class="tg-side__hint" data-tg-side-hint></span></p>',
            esc_html__('Add selected', 'turgor-exam-engine')
        );

        printf(
            '<noscript><p class="tg-side__hint">%s</p></noscript>',
            esc_html__(
                'This panel needs JavaScript. Use the lesson picker under Course content instead.',
                'turgor-exam-engine'
            )
        );

        echo '</div>';
    }

    /**
     * Open, or restricted with a price type - the setting that decides
     * whether CourseAccess::forUser() lets someone in without an enrollment
     * row at all. See CourseAccessSetting's own docblock for why this is the
     * only writer of turgee_course_access that is not the LearnDash importer.
     *
     * NO JAVASCRIPT NEEDED, MATCHING THE REST OF THIS METABOX'S PHILOSOPHY.
     * The price type select stays visible and posts even while Open is
     * picked - it is simply ignored on save (CourseAccessSetting::set()
     * clears it server-side) rather than hidden by a script that might not
     * have loaded.
     */
    public static function renderAccess(WP_Post $post): void
    {
        $current = CourseAccessSetting::get((int) $post->ID);
        $canSell = Capabilities::has('products');

        // A brand-new course on a site that cannot sell one starts as Free:
        // "Paid" with nothing to sell it would publish a course nobody can
        // get into. Stored courses keep whatever they were saved with.
        if ($post->post_status === 'auto-draft' && ! $canSell) {
            $current['price_type'] = 'free';
        }

        echo '<div class="tg-access">';

        echo '<p><strong>' . esc_html__('Who can open this course', 'turgor-exam-engine') . '</strong></p>';

        foreach (CourseAccessSetting::ACCESS_MODES as $mode) {
            printf(
                '<label style="display:block;margin-bottom:4px"><input type="radio" name="turgee_course_access_mode" value="%1$s"%2$s> %3$s</label>',
                esc_attr($mode),
                checked($current['access_mode'], $mode, false),
                esc_html($mode === 'open'
                    ? __('Open - no enrollment needed', 'turgor-exam-engine')
                    : __('Restricted - needs an enrollment', 'turgor-exam-engine'))
            );
        }

        echo '<p style="margin-top:12px"><strong>'
            . esc_html__('If restricted, how students get in', 'turgor-exam-engine') . '</strong></p>';

        echo '<select name="turgee_course_price_type" style="width:100%">';

        $labels = [
            'free'         => __('Free - one-click enrol, no payment', 'turgor-exam-engine'),
            'paid'         => __('Paid - one-time purchase', 'turgor-exam-engine'),
            'subscription' => __('Subscription - recurring payment', 'turgor-exam-engine'),
        ];

        foreach ($labels as $value => $label) {
            // Without Pro nothing can sell the course, so the two selling choices
            // are off - unless the course already has one, which is kept.
            $disabled = ! $canSell && $value !== 'free' && $current['price_type'] !== $value;

            printf(
                '<option value="%s"%s%s>%s</option>',
                esc_attr($value),
                selected($current['price_type'], $value, false),
                $disabled ? ' disabled' : '',
                esc_html($label)
            );
        }

        echo '</select>';

        printf(
            '<p class="description">%s</p>',
            $canSell
                ? esc_html__(
                    'A paid or subscription course also needs a Product that sells it. Build one under Products in the Turgor Exam Engine menu.',
                    'turgor-exam-engine'
                )
                : esc_html__(
                    'Paid and Subscription need Turgor Exam Engine Pro to sell the course, so they are switched off here. Choose Open or Free so students can get in.',
                    'turgor-exam-engine'
                )
        );

        echo '</div>';
    }

    /**
     * Reads the same posted fields renderAccess() draws, validated and
     * defaulted entirely inside CourseAccessSetting::set() - this is a thin
     * read of $_POST and nothing else, so the one place access can go wrong
     * stays the one place it is tested.
     *
     * @param array<string, mixed> $request
     */
    private static function saveAccess(int $postId, array $request): void
    {
        // ABSENT IS NOT EMPTY, same rule as the tree above: a request that
        // never drew this metabox (Quick Edit, a bulk status change, a REST
        // update) must leave whatever access decision is already on file
        // alone, not silently downgrade an Open course to Restricted because
        // a field it never sent read as blank.
        if (! isset($request['turgee_course_access_mode'])) {
            return;
        }

        CourseAccessSetting::set(
            $postId,
            sanitize_key($request['turgee_course_access_mode']),
            isset($request['turgee_course_price_type']) ? sanitize_key($request['turgee_course_price_type']) : ''
        );
    }

    /**
     * One tab's worth of the library.
     *
     * @param int[] $inCourse
     */
    private static function renderLibraryList(string $type, array $inCourse): void
    {
        printf(
            '<ul class="tg-side__list" data-tg-side-list="%s"%s>',
            esc_attr($type),
            $type === 'lesson' ? '' : ' hidden'
        );

        $posts = self::available($type, []);

        if ($posts === []) {
            echo '<li class="tg-side__empty">' . wp_kses(self::emptyMessage($type), Kses::allowed()) . '</li>';
        }

        foreach ($posts as $post) {
            $id    = (int) $post->ID;
            $title = self::titleOf($id, (string) $post->post_title, $type);

            printf(
                '<li class="tg-side__item" data-tg-item draggable="true" data-id="%1$d" data-title="%2$s">'
                . '<label class="tg-side__pick"><input type="checkbox" data-tg-side-check%3$s>'
                . '<span class="tg-side__name">%4$s</span></label>'
                . '<span class="tg-side__in" data-tg-side-in%5$s>%6$s</span>'
                . '</li>',
                (int) $id,
                // Lowercased once here rather than on every keystroke in the
                // filter: this list runs to several hundred rows.
                esc_attr(mb_strtolower($title)),
                $type === 'lesson' && in_array($id, $inCourse, true) ? ' disabled' : '',
                esc_html($title),
                $type === 'lesson' && in_array($id, $inCourse, true) ? '' : ' hidden',
                esc_html__('in this course', 'turgor-exam-engine')
            );
        }

        echo '</ul>';
    }

    /**
     * A ONE-SHOT ACTION, NOT A PERSISTED COURSE-LEVEL TOGGLE.
     *
     * the site owner, directly, after the per-lesson toggle shipped: "what if I want
     * to make full course sample" - ticking a box on every lesson one at a
     * time for a course of thirty is not what "the whole course" means to
     * an editor.
     *
     * There is deliberately no "this whole course is a sample" flag stored
     * anywhere. turgee_lesson_samples has no course-level row to hold one, and
     * inventing a second, course-wide concept that has to agree with
     * thirty individual lesson rows is exactly the kind of two-places-can-
     * disagree problem CourseAccess's own docblock warns about. So this
     * control does the same thing an editor would do by hand, once, for
     * every lesson at the time of THIS save - it is a bulk EDIT, not a
     * separate SETTING. Reopening the screen afterwards shows the real,
     * per-lesson truth: every row's own checkbox, exactly as it would if
     * ticked one at a time.
     *
     * A COURSE-WIDE SAMPLE, THEREFORE, IS NOT THE SAME THING AS
     * access_mode = 'open'
     *
     * An open course grants CourseAccess::userHasAccess() itself - no lock
     * icons, no buy CTA, and a student who already owns nothing according
     * to turgee_entitlements reads as fully enrolled everywhere, including the
     * storefront, which would wrongly hide the upsell for a course that is
     * still meant to be sold. Marking every LESSON a sample instead keeps
     * userHasAccess() false: the course page still shows its lock icons,
     * its progress bar and its "Buy this course" CTA exactly as it would
     * for any other unpurchased course, and every one of its lessons opens
     * anyway. A free-preview course, not a free course.
     *
     * A LESSON ADDED LATER DOES NOT INHERIT THIS
     *
     * Stated rather than silently missed: this applies to the lessons in
     * the course RIGHT NOW, at the moment this box is ticked and the course
     * saved. A lesson added afterwards starts locked like any other, and
     * needs its own tick - either on its own row, or by running this
     * control again.
     *
     * @param int[] $lessonIds
     */
    private static function renderSampleAllControl(array $lessonIds): void
    {
        if ($lessonIds === []) {
            return;
        }

        echo '<p class="tg-builder__sample-all">';

        printf(
            '<label><input type="checkbox" name="turgee_course_sample_all" value="1"> %s</label> ',
            esc_html__('Mark every lesson in this course as a free sample', 'turgor-exam-engine')
        );

        printf(
            '<select name="turgee_course_sample_all_requires_login">'
            . '<option value="0">%s</option>'
            . '<option value="1">%s</option>'
            . '</select>',
            esc_html__('Anyone, no login needed', 'turgor-exam-engine'),
            esc_html__('Signed in, not enrolled', 'turgor-exam-engine')
        );

        echo '</p>';
    }

    /**
     * Adding at the top level: a heading, or a lesson.
     *
     * @param int[] $chosen Lessons already in this course.
     */
    private static function renderToolbar(array $chosen): void
    {
        // The select is the old way to add a lesson, kept for the no-script
        // case and for people who like it; the Add content panel is the main
        // way now, so it is folded.
        echo '<details class="tg-builder__pickbox"><summary>' . esc_html__('Add an existing lesson from a list', 'turgor-exam-engine') . '</summary>';
        echo '<div class="tg-builder__add">';

        printf(
            '<label class="screen-reader-text" for="tg-builder-pick">%s</label>',
            esc_html__('Lesson to add', 'turgor-exam-engine')
        );

        echo '<select id="tg-builder-pick" name="turgee_course_add" data-tg-builder-pick>';

        // A BLANK FIRST OPTION, and it is load-bearing. The select posts with
        // the course whether or not anybody touched it, so without an empty
        // default every save would silently add whichever lesson happened to
        // sort first.
        printf(
            '<option value="">%s</option>',
            esc_html__('Choose a lesson…', 'turgor-exam-engine')
        );

        self::options('lesson', $chosen);

        echo '</select> ';

        printf(
            '<button type="button" class="button" data-tg-builder-add>%s</button> ',
            esc_html__('Add lesson', 'turgor-exam-engine')
        );

        // WITHOUT JAVASCRIPT the button does nothing, so the select carries a
        // name of its own and save() appends whatever it holds. One lesson per
        // save rather than several, which is slower and still works.
        printf(
            '<noscript><p>%s</p></noscript>',
            esc_html__('Choose a lesson and save the course to add it.', 'turgor-exam-engine')
        );

        // THE BUILDER ARRANGES LESSONS, IT DOES NOT WRITE THEM - so on a new
        // site the list above is empty and "Add lesson" has nothing to add.
        // Said here, with the way to make one, rather than leaving a button
        // that silently does nothing. The script also uses this line when the
        // button is pressed with nothing chosen.
        echo '<p class="tg-builder__hint" data-tg-builder-hint aria-live="polite">';

        if (self::available('lesson', []) === []) {
            echo wp_kses(self::emptyMessage('lesson'), Kses::allowed());
        }

        echo '</p>';

        echo '</div></details>';
    }

    /**
     * The structure buttons, above the outline where the work starts: click
     * one and a row appears, ready to type its heading into. They add at the
     * level of the selected row.
     */
    private static function renderStructureButtons(): void
    {
        echo '<div class="tg-builder__struct">';

        printf(
            '<button type="button" class="button button-primary" data-tg-add-section>+ %s</button> ',
            esc_html__('Section', 'turgor-exam-engine')
        );

        printf(
            '<button type="button" class="button" data-tg-add-group>+ %s</button> ',
            esc_html__('Topic', 'turgor-exam-engine')
        );

        // A quiz in the course itself - a test between lessons or a final
        // exam - rather than inside a lesson.
        printf(
            '<button type="button" class="button" data-tg-add-course-quiz>+ %s</button>',
            esc_html__('Quiz in the course', 'turgor-exam-engine')
        );

        echo '</div>';
    }

    /**
     * "No lessons yet." - the empty state for a picker, pointing at the
     * Create and add field in the side panel (Admin\QuickCreate).
     */
    private static function emptyMessage(string $type): string
    {
        $postType = Types::names()[$type] ?? '';

        if ($postType === '') {
            return '';
        }

        $messages = [
            'lesson' => __('No lessons yet. Type a title under Add content and click Create and add.', 'turgor-exam-engine'),
            'topic'  => __('No sub-lessons yet. Type a title above and click Create and add.', 'turgor-exam-engine'),
            'quiz'   => __('No quizzes yet. Type a title above and click Create and add.', 'turgor-exam-engine'),
        ];

        return esc_html($messages[$type] ?? $messages['lesson']);
    }

    /**
     * What the screen is not telling you.
     */
    private static function renderFootnotes(int $courseId): void
    {
        echo '<p class="description">'
            . (ImportPage::relevant()
                ? esc_html__(
                    'Saved with the course. Re-running the LearnDash import will replace this with LearnDash\'s.',
                    'turgor-exam-engine'
                )
                : esc_html__('Saved with the course.', 'turgor-exam-engine'))
            . '</p><p class="description">'
            . esc_html__('Press Update to save changes to this outline. To write a lesson, use its Edit link: it opens the normal WordPress editor in a new tab, where you can use any block or page builder.', 'turgor-exam-engine')
            . '</p>';
    }

    /**
     * The options of one picker.
     *
     * A plain <select>, not a search field talking to an endpoint: there are
     * 194 lessons and a few hundred quizzes, which a browser renders instantly
     * and can be typed into to jump. The quiz BUILDER searches, because the
     * question bank is 26,937 rows - that is the size at which this choice
     * flips, and it is a measurement rather than a house style.
     *
     * @param int[] $exclude
     */
    private static function options(string $type, array $exclude): void
    {
        foreach (self::available($type, $exclude) as $post) {
            printf(
                '<option value="%d">%s</option>',
                (int) $post->ID,
                esc_html(self::titleOf((int) $post->ID, (string) $post->post_title, $type))
            );
        }
    }

    /**
     * @param int[] $exclude
     * @return WP_Post[]
     */
    private static function available(string $type, array $exclude): array
    {
        $postType = in_array($type, self::PICKERS, true) ? Types::names()[$type] : '';

        if ($postType === '' || ! post_type_exists($postType)) {
            return [];
        }

        /** @var WP_Post[] $posts */
        $posts = get_posts([
            'post_type'        => $postType,
            'post_status'      => ['publish', 'draft', 'pending', 'private'],
            'post__not_in'     => $exclude === [] ? [] : $exclude, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- admin picker, excluding the few steps already in this course
            'orderby'          => 'title',
            'order'            => 'ASC',
            'posts_per_page'   => -1,
            'suppress_filters' => false,
        ]);

        return $posts;
    }

    /**
     * Which OTHER courses hold these lessons.
     *
     * One query for the whole screen. The per-lesson version of this question
     * is CourseAccess::courseIdsForStep, which is right for one step and wrong
     * for thirty-three rows.
     *
     * @param int[] $lessonIds
     * @return array<int, string[]> Lesson ID => other course titles.
     */
    public static function sharedLessons(int $courseId, array $lessonIds): array
    {
        global $wpdb;

        $lessonIds = array_values(array_unique(array_filter(
            array_map('intval', $lessonIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($lessonIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($lessonIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT cs.item_id, p.ID AS course_id, p.post_title
               FROM %i cs
               INNER JOIN %i p ON p.ID = cs.course_id
              WHERE cs.item_type = %s
                AND cs.course_id != %d
                AND cs.item_id IN ('
            . $placeholders
            . ')
              ORDER BY p.post_title ASC',
            Tables::courseStructure(),
            $wpdb->posts,
            'lesson',
            $courseId,
            ...$lessonIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $shared = [];

        foreach ($rows as $row) {
            $title = trim((string) $row->post_title);

            $shared[(int) $row->item_id][] = $title === ''
                ? sprintf(
                    /* translators: %d: post ID of a course with no title */
                    __('course #%d', 'turgor-exam-engine'),
                    (int) $row->course_id
                )
                : $title;
        }

        return $shared;
    }

    /**
     * Quiz rows attached to the course itself rather than to a lesson.
     */
    public static function courseLevelQuizzes(int $courseId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i
              WHERE course_id = %d AND item_type = %s',
            Tables::courseStructure(),
            $courseId,
            'quiz'
        ));
    }

    /**
     * @param list<array{type:string,id:int,title:string,depth:int}> $nodes
     * @return int[]
     */
    public static function lessonIdsIn(array $nodes): array
    {
        $ids = [];

        foreach ($nodes as $node) {
            if ($node['type'] === 'lesson' && $node['id'] > 0) {
                $ids[] = $node['id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param list<array{type:string,id:int,title:string,depth:int}> $nodes
     */
    private static function primePostCache(array $nodes): void
    {
        $ids = [];

        foreach ($nodes as $node) {
            if ($node['type'] !== 'section' && $node['type'] !== 'group' && $node['id'] > 0) {
                $ids[] = $node['id'];
            }
        }

        if ($ids === []) {
            return;
        }

        // Not get_posts(): a trashed step must still resolve to something the
        // row can render, and _prime_post_caches loads whatever is there
        // rather than filtering by status.
        _prime_post_caches(array_values(array_unique($ids)), false, false);
    }

    /**
     * "Lesson", or "Lessons" when there are several.
     *
     * Whole words per number rather than a "%s(s)" - _n() exists because
     * plurals are not a suffix in most languages, and the tally line is read
     * far more often than it is written.
     */
    public static function kindLabel(string $type, int $count = 1): string
    {
        switch ($type) {
            case 'section':
                /* translators: %d: how many sections */
                return _n('section', 'sections', $count, 'turgor-exam-engine');
            case 'group':
                return _n('topic', 'topics', $count, 'turgor-exam-engine');
            case 'topic':
                return _n('sub-lesson', 'sub-lessons', $count, 'turgor-exam-engine');
            case 'quiz':
                return _n('quiz', 'quizzes', $count, 'turgor-exam-engine');
            default:
                return _n('lesson', 'lessons', $count, 'turgor-exam-engine');
        }
    }

    /**
     * "Lesson" - the name of the type, for a label rather than a count.
     *
     * Separate from kindLabel because that one is lowercase and plural-aware
     * for the tally line, and a badge reading "lessons" would be wrong on
     * every row.
     */
    public static function typeName(string $type): string
    {
        switch ($type) {
            case 'section':
                return __('Section', 'turgor-exam-engine');
            case 'group':
                return __('Topic', 'turgor-exam-engine');
            case 'topic':
                return __('Sub-lesson', 'turgor-exam-engine');
            case 'quiz':
                return __('Quiz', 'turgor-exam-engine');
            default:
                return __('Lesson', 'turgor-exam-engine');
        }
    }

    /**
     * The badge on a row: one letter, the way a course tree scans best.
     */
    public static function badgeLetter(string $type): string
    {
        switch ($type) {
            case 'section':
                return _x('S', 'section badge', 'turgor-exam-engine');
            case 'group':
                return _x('T', 'topic badge', 'turgor-exam-engine');
            case 'topic':
                return _x('SL', 'sub-lesson badge', 'turgor-exam-engine');
            case 'quiz':
                return _x('Q', 'quiz badge', 'turgor-exam-engine');
            default:
                return _x('L', 'lesson badge', 'turgor-exam-engine');
        }
    }

    /**
     * A title that is never empty.
     *
     * An untitled draft renders as a blank row with a Remove button and no way
     * to tell what it is - and this site has stray lessons titled nothing at
     * all, which is how `lesson-15` was found.
     */
    public static function titleOf(int $postId, string $title, string $type = 'lesson'): string
    {
        $title = trim(wp_strip_all_tags($title));

        if ($title !== '') {
            return $title;
        }

        switch ($type) {
            case 'topic':
                /* translators: %d: post ID of a topic with no title */
                return sprintf(__('(untitled topic #%d)', 'turgor-exam-engine'), $postId);
            case 'quiz':
                /* translators: %d: post ID of a quiz with no title */
                return sprintf(__('(untitled quiz #%d)', 'turgor-exam-engine'), $postId);
            default:
                /* translators: %d: post ID of a lesson with no title */
                return sprintf(__('(untitled lesson #%d)', 'turgor-exam-engine'), $postId);
        }
    }

    /**
     * Writes the posted tree.
     *
     * EVERY GUARD IS HERE AND NOT IN THE FORM. A metabox is drawn for people
     * who may edit the course, and that is a fact about the page rather than
     * about the request - anybody can POST to post.php.
     */
    public static function save(int $postId, WP_Post $post): void
    {
        if (BuilderRequest::isAutosave()) {
            return;
        }

        if ($post->post_type !== Types::course()) {
            return;
        }

        if (! current_user_can('edit_post', $postId)) {
            return;
        }

        $nonce = isset($_POST[self::NONCE]) ? sanitize_key(wp_unslash($_POST[self::NONCE])) : '';

        if ($nonce === '' || wp_verify_nonce($nonce, self::NONCE) === false) {
            return;
        }

        $request = BuilderRequest::textFields([
            TreeRequest::FIELD,
            TreeRequest::ORDER,
            'turgee_course_add',
            'turgee_course_access_mode',
            'turgee_course_price_type',
            'turgee_course_sample_all',
            'turgee_course_sample_all_requires_login',
        ]);

        // ABSENT IS NOT EMPTY. A course saved from a screen that never drew
        // this metabox - Quick Edit, a bulk status change, a REST update -
        // posts no tree at all, and treating that as "the editor removed
        // everything" would empty a course by publishing it.
        if (! TreeRequest::present($request)) {
            return;
        }

        // WRITING A TRUNCATED TREE IS WORSE THAN NOT SAVING. PHP's
        // max_input_vars discards everything past its limit without a word, so
        // a long enough course arrives here missing its last rows and looking
        // completely ordinary. Refusing, loudly, is the only honest response:
        // the alternative is a course that quietly loses lessons on save.
        if (TreeRequest::truncated($request)) {
            set_transient(self::NOTICE . $postId, [
                __(
                    'The course content was NOT saved, because this course is longer than your server accepts in one save. Nothing was changed. Ask your web host to raise the PHP setting "max_input_vars" (for example to 5000), or split the course into two.',
                    'turgor-exam-engine'
                ),
            ], 60);

            return;
        }

        $nodes = TreeRequest::nodes($request);

        // The no-JavaScript path: the picker posts its own value, appended at
        // the end. With JavaScript the row is already in the tree above and
        // this is a duplicate, which CourseTree::plan drops rather than
        // failing the save on the unique key.
        $added = isset($request['turgee_course_add']) ? (int) $request['turgee_course_add'] : 0;

        if ($added > 0) {
            $nodes[] = ['type' => 'lesson', 'id' => $added, 'title' => '', 'depth' => 0];
        }

        try {
            $dropped = CourseTree::set($postId, $nodes);
            self::saveSamples($postId, $nodes, $request);
            self::applySampleAll($postId, $nodes, $request);
            self::saveAccess($postId, $request);
        } catch (Throwable $e) {
            // Nothing was written - the writer rolls back before it throws.
            $dropped = [$e->getMessage()];
        }

        if ($dropped !== []) {
            set_transient(self::NOTICE . $postId, $dropped, 60);
        }
    }

    /**
     * Writes every lesson row's own "Free sample" checkbox and login-required
     * choice.
     *
     * ONLY FOR LESSON IDS $nodes ALREADY VALIDATED. $request's own
     * turgee_tree[key][id] is a claim, exactly like TreeRequest's own docblock
     * says about the tree fields it validates - this reads the SAME raw
     * fields but for the sample-specific keys TreeRequest::node() ignores,
     * so it re-checks against $nodes (already checked against the post
     * type it claims) rather than trusting a posted ID a second time.
     *
     * @param list<array{type:string,id:int,title:string,depth:int}> $nodes
     * @param array<string, mixed> $request
     */
    private static function saveSamples(int $courseId, array $nodes, array $request): void
    {
        $validLessonIds = [];

        foreach ($nodes as $node) {
            if ($node['type'] === 'lesson' && $node['id'] > 0) {
                $validLessonIds[$node['id']] = true;
            }
        }

        $fields = isset($request[TreeRequest::FIELD]) && is_array($request[TreeRequest::FIELD])
            ? $request[TreeRequest::FIELD]
            : [];

        foreach ($fields as $row) {
            if (! is_array($row) || ($row['type'] ?? '') !== 'lesson') {
                continue;
            }

            $lessonId = isset($row['id']) ? (int) $row['id'] : 0;

            if (! isset($validLessonIds[$lessonId])) {
                continue;
            }

            $isSample      = isset($row['is_sample']);
            $requiresLogin = isset($row['requires_login']) && (string) $row['requires_login'] === '1';

            LessonSamples::set($courseId, $lessonId, $isSample, $requiresLogin);
        }
    }

    /**
     * "Mark every lesson in this course as a free sample" - see
     * renderSampleAllControl() for why this is a bulk edit applied once
     * rather than a stored course-level flag.
     *
     * RUNS AFTER saveSamples() AND OVERRIDES IT. Ticking this box is a
     * stronger, more explicit instruction for this one save than whatever
     * each row's own checkbox happened to say - an editor reaching for
     * "the whole course" should not have it silently partly refused because
     * one row's tickbox was left over from before.
     *
     * @param list<array{type:string,id:int,title:string,depth:int}> $nodes
     * @param array<string, mixed> $request
     */
    private static function applySampleAll(int $courseId, array $nodes, array $request): void
    {
        if (! isset($request['turgee_course_sample_all'])) {
            return;
        }

        $requiresLogin = isset($request['turgee_course_sample_all_requires_login'])
            && (string) $request['turgee_course_sample_all_requires_login'] === '1';

        foreach ($nodes as $node) {
            if ($node['type'] === 'lesson' && $node['id'] > 0) {
                LessonSamples::set($courseId, $node['id'], true, $requiresLogin);
            }
        }
    }

    /**
     * Says what the save could not do.
     *
     * A save that silently discards a step is one an editor hears about from a
     * student. The transient is read once and cleared, because the complaint
     * belongs to the save that made it.
     */
    public static function notice(): void
    {
        $post = get_post();

        if (! $post instanceof WP_Post || $post->post_type !== Types::course()) {
            return;
        }

        $messages = get_transient(self::NOTICE . (int) $post->ID);

        if (! is_array($messages) || $messages === []) {
            return;
        }

        delete_transient(self::NOTICE . (int) $post->ID);

        echo '<div class="notice notice-warning"><p>'
            . esc_html__('The course was saved, with changes:', 'turgor-exam-engine')
            . '</p><ul>';

        foreach ($messages as $message) {
            echo '<li>' . esc_html((string) $message) . '</li>';
        }

        echo '</ul></div>';
    }

    private static function pluginFile(): string
    {
        return defined('TURGEE_FILE')
            ? (string) TURGEE_FILE
            : dirname(__DIR__, 2) . '/turgor-exam-engine.php';
    }
}
