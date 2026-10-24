<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Throwable;
use Turgor\LMS\Assets;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Read\PaperReader;
use Turgor\LMS\Read\QuestionCategories;
use Turgor\LMS\Read\QuestionSearch;
use Turgor\LMS\Render\Kses;
use Turgor\LMS\Score\QuestionTypes;
use Turgor\LMS\Write\QuestionWriter;
use Turgor\LMS\Write\QuizPool;
use Turgor\LMS\Write\QuizSettings;
use Turgor\LMS\Write\QuizStructure;
use Turgor\LMS\Write\QuizWindow;
use Turgor\LMS\Write\ReviewPolicy;
use WP_Post;

/**
 * The quiz builder: which questions a quiz asks, and in what order.
 *
 * THE SAME FORM AS THE COURSE BUILDER, WITH ONE PART IT CANNOT SHARE
 *
 * Saved with the post, hidden inputs carrying the order, drag to reorder. All
 * of that is CourseBuilder's shape and for the same reasons.
 *
 * What cannot be shared is the picker. There are 194 lessons and a <select>
 * renders them instantly; there are 26,937 questions and it does not. So this
 * one searches, over admin-ajax, and that is the only asynchronous thing here -
 * finding a question is a read, and a read that fails leaves nothing damaged.
 * The save is still a form post.
 *
 * IT SHOWS WHETHER A QUESTION CAN BE MARKED
 *
 * QuestionTypes::AUTO_GRADED is four types: single, multiple, cloze_answer
 * and free_answer. The site also holds sort_answer and matrix_sort_answer,
 * which this engine cannot mark, and 54 questions whose `type` column is not a type
 * at all but a fragment of an answer that LearnDash stored wrong years ago.
 *
 * A quiz carrying one of those is refused to students rather than sat, because
 * the alternative is handing somebody a zero on a question nobody marked. That
 * is the right behaviour and it is invisible from the editor - a quiz that
 * simply will not open, with nothing on the screen saying why. So the builder
 * says it here, on the row, at the moment somebody is choosing.
 *
 * QUESTIONS ARE ROWS, NOT POSTS
 *
 * Same rule as everywhere in src/: no wp_insert_post, no update_post_meta,
 * enforced by a static test. Questions live in turgee_questions - imported
 * from LearnDash, or written here with the composer
 * (QuestionWriter) - and this arranges them.
 */
final class QuizBuilder
{

    public const NONCE = 'turgee_quiz_builder';

    public const FIELD = 'turgee_quiz_questions';

    public const SEARCH_ACTION = 'turgee_quiz_search_questions';


    /** Where a save's complaints wait for the redirect that shows them. */
    public const NOTICE = 'turgee_quiz_builder_notice_';

    public static function boot(): void
    {
        // Generic hooks: the quiz type is known only once Content\Types has
        // decided, after this boots.
        add_action('add_meta_boxes', [self::class, 'addMetaBox']);
        add_action('save_post', [self::class, 'save'], 10, 2);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('wp_ajax_' . self::SEARCH_ACTION, [self::class, 'handleSearch']);
        add_action('admin_notices', [self::class, 'notice']);
    }

    public static function addMetaBox(string $postType = ''): void
    {
        if ($postType !== '' && $postType !== Types::quiz()) {
            return;
        }

        add_meta_box(
            'turgee-quiz-builder',
            __('Questions', 'turgor-exam-engine'),
            [self::class, 'render'],
            Types::quiz(),
            'normal',
            'high'
        );
    }

    public static function enqueue(string $hook): void
    {
        if (! in_array($hook, ['post.php', 'post-new.php'], true)) {
            return;
        }

        if (get_post_type() !== Types::quiz()) {
            return;
        }

        $base = Assets::url();

        // For the composer's "Add image" button - see mediaButton().
        wp_enqueue_media();

        wp_enqueue_style('turgee-course-builder', $base . 'course-builder.css', [], Assets::version('course-builder.css'));
        wp_enqueue_script('turgee-quiz-builder', $base . 'quiz-builder.js', [], Assets::version('quiz-builder.js'), true);
        CourseBuilder::enqueueGuard();
        CourseBuilder::enqueuePaneOpener();

        wp_localize_script('turgee-quiz-builder', 'turgeeQuizBuilder', [
            'ajaxUrl'  => admin_url('admin-ajax.php'),
            'action'   => self::SEARCH_ACTION,

            // A nonce of its OWN, not the save nonce. The search is a
            // different capability question from the write, and reusing one
            // token for both means a leak of the read token is a write token.
            'nonce'    => wp_create_nonce(self::SEARCH_ACTION),
            'editUrl'  => QuestionBank::url(['action' => 'edit', 'question' => '__ID__']),
            'strings'  => [
                'searching' => __('Searching…', 'turgor-exam-engine'),
                'none'      => __('No questions match that.', 'turgor-exam-engine'),
                'failed'    => __('Search failed. Please try again.', 'turgor-exam-engine'),
                'add'       => __('Add', 'turgor-exam-engine'),
                'remove'    => __('Remove', 'turgor-exam-engine'),
                'up'        => __('Move up', 'turgor-exam-engine'),
                'down'      => __('Move down', 'turgor-exam-engine'),
                'edit'      => __('Edit', 'turgor-exam-engine'),
                'short'     => __('Type at least two characters.', 'turgor-exam-engine'),
            ],
        ]);
    }

    public static function render(WP_Post $post): void
    {
        $quizId = QuizStructure::quizIdForPost((int) $post->ID);

        wp_nonce_field(self::NONCE, self::NONCE);

        echo '<div class="tg-builder">';

        // A QUIZ LEARNDASH OWNS BUT NOBODY HAS IMPORTED is the only case that
        // gets refused here, and it has to be: writing rows for it now would
        // put a native turgee_quizzes row on the same quiz_post_id the importer
        // will later upsert against, and that import would then report failure
        // on a quiz that had in fact arrived.
        //
        // This used to refuse EVERY quiz without an imported row, which meant
        // a quiz somebody had just created - one LearnDash has never heard of
        // and never will - could not be edited at all. The composer was
        // unreachable in exactly the case it exists for.
        if ($quizId <= 0 && QuizStructure::belongsToLearnDash((int) $post->ID)) {
            echo '<p class="tg-builder__empty">'
                . esc_html__(
                    'This quiz came from LearnDash and has not been imported yet, so its questions cannot be edited here. Run the quiz import first.',
                    'turgor-exam-engine'
                )
                . '</p></div>';

            return;
        }

        if ($quizId <= 0) {
            // Nothing is written until the editor presses Update, so the
            // screen says what pressing it will do rather than creating a row
            // because somebody opened a page.
            printf(
                '<p class="tg-builder__note">%s</p>',
                esc_html__(
                    'This is a new quiz. Add questions below, or write new ones, then press Publish or Save draft. Nothing is saved until you do.',
                    'turgor-exam-engine'
                )
            );
        }

        // On a new quiz too. It has no row yet, so it shows what it will get
        // - every setting on the site default - and save() creates the row
        // and writes whatever the editor changed, in the same Update.
        self::renderSettings($quizId);

        $sections = $quizId > 0 ? QuizStructure::sections($quizId) : [];

        // Sections can be named on a new quiz too; they are saved with it.
        self::renderSections($sections);

        if ($quizId > 0) {
            self::renderPools($quizId, $sections);
        }

        $chosen    = $quizId > 0 ? QuizStructure::questionIds($quizId) : [];
        $questions = self::decorate(QuestionSearch::byIds($chosen));
        $placed    = $quizId > 0 ? QuizStructure::questionSections($quizId) : [];

        // What a question added by search gets, cloned by quiz-builder.js.
        if ($sections !== []) {
            echo wp_kses(self::sectionSelect($sections, 0, null), Kses::allowed());
        }

        // THE LIST IS ALWAYS POSTED, EVEN WHEN IT IS EMPTY. A browser sends
        // no key at all for zero inputs, so without this a brand-new quiz -
        // or one whose last question was just removed - posts exactly what
        // Quick Edit does, and save() leaves it alone: the new quiz's
        // composer question was discarded, and the last
        // question could never be removed. 0 is not a question id;
        // CourseStructure::clean() drops it. Outside the <ol>, so the
        // script's rows never touch it.
        printf('<input type="hidden" name="%s[]" value="0">', esc_attr(self::FIELD));

        echo '<ol class="tg-builder__steps" data-tg-builder-steps>';

        foreach ($questions as $question) {
            echo wp_kses(self::row($question, $sections, $placed[$question['id']] ?? 0), Kses::allowed());
        }

        echo '</ol>';

        printf(
            '<p class="tg-builder__empty"%s>%s</p>',
            $questions === [] ? '' : ' hidden',
            esc_html__('No questions yet. Search below to add one.', 'turgor-exam-engine')
        );

        self::renderSearch();
        self::renderComposer((int) $post->ID);

        echo '</div>';
    }

    /**
     * The four settings with real backing (time limit, passing score,
     * retake limit, question pagination) - global defaults live on their
     * own "Quiz Settings" page under the LMS menu; this is where ONE quiz
     * overrides them, or opts into following whatever the site default is.
     *
     * See the quiz settings design notes.
     */
    private static function renderSettings(int $quizId): void
    {
        $own = $quizId > 0 ? QuizSettings::ownValues($quizId) : [
            'time_limit'                      => null,
            'passing_percent'                 => null,
            'max_attempts'                    => null,
            'questions_per_page'              => null,
            'uses_default_time_limit'         => true,
            'uses_default_passing_percent'    => true,
            'uses_default_max_attempts'       => true,
            'uses_default_questions_per_page' => true,
        ];
        $defaults = QuizSettings::defaults();

        echo '<fieldset class="tg-quiz-settings"><legend>'
            . esc_html__('Quiz settings', 'turgor-exam-engine') . '</legend>';

        // Minutes on screen, seconds in the column - nobody sets a three-hour
        // paper as 10800. The field has its own name so a client still
        // posting turgee_quiz_settings[time_limit] in seconds keeps working.
        self::settingRow(
            'time_limit',
            __('Time limit (minutes)', 'turgor-exam-engine'),
            QuizSettings::secondsToMinutes($own['time_limit']),
            $own['uses_default_time_limit'],
            $defaults['time_limit'] === null
                ? __('untimed', 'turgor-exam-engine')
                : sprintf(
                    /* translators: %s: a number of minutes */
                    __('%s min', 'turgor-exam-engine'),
                    QuizSettings::secondsToMinutes($defaults['time_limit'])
                ),
            'time_limit_minutes'
        );

        self::settingRow(
            'passing_percent',
            __('Passing score (%)', 'turgor-exam-engine'),
            $own['passing_percent'],
            $own['uses_default_passing_percent'],
            $defaults['passing_percent'] === null
                ? __('any submitted attempt passes', 'turgor-exam-engine')
                : $defaults['passing_percent']
        );

        self::settingRow(
            'max_attempts',
            __('Retake limit', 'turgor-exam-engine'),
            $own['max_attempts'],
            $own['uses_default_max_attempts'],
            $defaults['max_attempts'] === null ? __('unlimited', 'turgor-exam-engine') : $defaults['max_attempts']
        );

        self::settingRow(
            'questions_per_page',
            __('Questions per page', 'turgor-exam-engine'),
            $own['questions_per_page'],
            $own['uses_default_questions_per_page'],
            $defaults['questions_per_page']
        );

        self::renderShuffleRow($quizId);
        self::renderNegativeMarkingRow($quizId);
        self::renderOpenToAllRow($quizId);
        self::renderWindowRow($quizId);
        self::renderReviewRow($quizId);

        echo '</fieldset>';
    }

    /**
     * Question/answer order, shuffled per attempt rather than fixed. No
     * "use site default" here, unlike the four settings above - a shuffle
     * is naturally a per-quiz yes/no with an off default, the same shape
     * WpProQuiz's own quiz settings screen gave it, not a value with a
     * site-wide fallback worth inheriting.
     *
     * Writes turgee_quizzes.randomize_questions/randomize_answers directly,
     * bypassing QuizSettings entirely - see PaperReader::shuffled() for
     * where these are actually read.
     */
    private static function renderShuffleRow(int $quizId): void
    {
        $randomization = $quizId > 0
            ? QuizStructure::randomization($quizId)
            : ['questions' => false, 'answers' => false];

        printf(
            '<p class="tg-quiz-settings__row"><label><input type="checkbox" name="turgee_quiz_randomize_questions" '
                . 'value="1" %s> %s</label></p>',
            checked($randomization['questions'], true, false),
            esc_html__('Shuffle question order for each attempt', 'turgor-exam-engine')
        );

        printf(
            '<p class="tg-quiz-settings__row"><label><input type="checkbox" name="turgee_quiz_randomize_answers" '
                . 'value="1" %s> %s</label></p>',
            checked($randomization['answers'], true, false),
            esc_html__('Shuffle answer order for each attempt', 'turgor-exam-engine')
        );
    }

    /**
     * Negative marking for this quiz: on/off, and the share of a question's
     * marks a wrong answer costs when the question sets no penalty of its
     * own. A question's own "Negative marks" value always wins.
     */
    private static function renderOpenToAllRow(int $quizId): void
    {
        printf(
            '<p class="tg-quiz-settings__row"><label><input type="checkbox" name="turgee_quiz_open_to_all" '
                . 'value="1" %s> %s</label><br><span class="description">%s</span></p>',
            checked($quizId > 0 && QuizStructure::openToAll($quizId), true, false),
            esc_html__('Open to every signed-in student', 'turgor-exam-engine'),
            esc_html__('For a standalone mock test: anyone signed in can take it from its own page, without a course or an enrolment. Leave off for a quiz that should only open inside its course.', 'turgor-exam-engine')
        );
    }

    /**
     * When the quiz opens and closes. Entered in the site's timezone, stored in
     * UTC (Write\QuizWindow). Blank means no limit at that end.
     */
    private static function renderWindowRow(int $quizId): void
    {
        $window = $quizId > 0
            ? QuizWindow::forUser(0, $quizId)
            : ['opens_at' => null, 'closes_at' => null];

        printf(
            '<p class="tg-quiz-settings__row"><label>%1$s <input type="datetime-local" name="turgee_quiz_opens_at" value="%2$s"></label> '
                . '<label>%3$s <input type="datetime-local" name="turgee_quiz_closes_at" value="%4$s"></label><br>'
                . '<span class="description">%5$s</span></p>',
            esc_html__('Opens', 'turgor-exam-engine'),
            esc_attr(QuizWindow::utcToLocalInput($window['opens_at'])),
            esc_html__('Closes', 'turgor-exam-engine'),
            esc_attr(QuizWindow::utcToLocalInput($window['closes_at'])),
            esc_html(sprintf(
                /* translators: %s: the site's timezone, e.g. Asia/Kolkata */
                __('For a live test. Times are in your site\'s timezone (%s). Nobody can start the quiz outside this window, and anyone still sitting it when it closes is stopped then. Leave blank for no limit.', 'turgor-exam-engine'),
                wp_timezone_string()
            ))
        );
    }

    /**
     * When students may see the answers: the site default, or this quiz's own.
     */
    private static function renderReviewRow(int $quizId): void
    {
        $own = $quizId > 0 ? ReviewPolicy::own($quizId) : null;

        echo '<p class="tg-quiz-settings__row"><label>' . esc_html__('Show answers to students', 'turgor-exam-engine')
            . ' <select name="turgee_quiz_review_policy">';

        printf(
            '<option value=""%s>%s</option>',
            selected($own, null, false),
            esc_html(sprintf(
                /* translators: %s: the site default, e.g. "Straight after submitting" */
                __('Site default (%s)', 'turgor-exam-engine'),
                ReviewPolicy::labels()[ReviewPolicy::siteDefault()]
            ))
        );

        foreach (ReviewPolicy::labels() as $policy => $label) {
            printf('<option value="%s"%s>%s</option>', esc_attr($policy), selected($own, $policy, false), esc_html($label));
        }

        echo '</select></label><br><span class="description">'
            . esc_html__('Hold the answers back for an exam that can be retaken or is still running. The score is always shown.', 'turgor-exam-engine')
            . '</span></p>';
    }

    private static function renderNegativeMarkingRow(int $quizId): void
    {
        $negative = $quizId > 0
            ? QuizStructure::negativeMarking($quizId)
            : ['enabled' => false, 'rate' => 0.0];
        $percent  = round($negative['rate'] * 100, 2);

        printf(
            '<p class="tg-quiz-settings__row"><label><input type="checkbox" name="turgee_quiz_negative_marking" '
                . 'value="1" %s> %s</label></p>',
            checked($negative['enabled'], true, false),
            esc_html__('Negative marking: deduct marks for wrong answers', 'turgor-exam-engine')
        );

        printf(
            '<p class="tg-quiz-settings__row"><label for="turgee-quiz-negative-rate">%s</label> '
                . '<input type="number" id="turgee-quiz-negative-rate" name="turgee_quiz_negative_rate" value="%s" min="0" max="100" step="0.01" class="small-text"> %%'
                . '<br><span class="description">%s</span></p>',
            esc_html__('Deduct', 'turgor-exam-engine'),
            esc_attr((string) $percent),
            esc_html__('of a question\'s marks for each wrong answer, when the question has no negative marks of its own (for example 25 for a +4 / -1 paper). Unanswered questions are never penalised.', 'turgor-exam-engine')
        );
    }

    /**
     * ONE ROW, EDITABLE VALUE NEXT TO ITS OWN OVERRIDE CHECKBOX
     *
     * The value field stays enabled even while the checkbox is ticked -
     * disabling it would stop it posting at all, and the design's own
     * "unlosable" rule needs the quiz's stored value to survive a save made
     * while the box is ticked, not just while it happens to be unticked.
     * quiz-builder.js dims it for clarity; save() is what actually decides
     * whether the posted value gets written, from the checkbox alone.
     */
    private static function settingRow(
        string $setting,
        string $label,
        ?string $value,
        bool $usesDefault,
        string $defaultDisplay,
        string $inputName = ''
    ): void {
        printf(
            '<p class="tg-quiz-settings__row" data-tg-setting-row>'
            . '<label>%s <input type="number" step="any" min="0" name="turgee_quiz_settings[%s]" value="%s" data-tg-setting-value></label> '
            . '<label class="tg-quiz-settings__default">'
            . '<input type="checkbox" name="turgee_quiz_settings_use_default[%s]" value="1" %s data-tg-setting-default> %s'
            . '</label></p>',
            esc_html($label),
            esc_attr($inputName === '' ? $setting : $inputName),
            esc_attr((string) $value),
            esc_attr($setting),
            checked($usesDefault, true, false),
            esc_html(sprintf(
                /* translators: %s: the site's current default value or description */
                __('Use site default (currently: %s)', 'turgor-exam-engine'),
                $defaultDisplay
            ))
        );
    }

    /**
     * The paper's sections: Reasoning, Quantitative Aptitude and so on.
     *
     * Students see each section's title as a heading over its questions.
     * The standard player times the whole quiz, and Exam Mode (Pro) times its
     * own topics, so there is no per-section time box here - only a pointer
     * to Exam Mode for papers that need one.
     *
     * @param list<array{id:int, title:string, position:int, time_limit:?int}> $sections
     */
    private static function renderSections(array $sections): void
    {
        printf(
            '<fieldset class="tg-quiz-settings tg-quiz-sections"><legend>%s</legend><p class="description">%s</p>',
            esc_html__('Sections', 'turgor-exam-engine'),
            esc_html__('Split the paper into parts, such as Reasoning and Quantitative Aptitude. Students see each title as a heading over its questions, and each question below has a box to choose its section. A new section can be chosen for questions once the quiz is updated.', 'turgor-exam-engine')
        );

        // No time-limit column. Nothing reads a section's time_limit: the
        // standard player times the whole paper, and Exam Mode (Pro) takes
        // its section timers from each topic's Minutes on the exam's own
        // screen. A stored value is still posted back hidden so saving the
        // quiz never clears it.
        echo '<input type="hidden" name="turgee_quiz_sections_posted" value="1">';
        echo '<table class="tg-quiz-sections__table"><thead><tr><th>'
            . esc_html__('Title', 'turgor-exam-engine') . '</th>'
            . '<th>' . esc_html__('Remove', 'turgor-exam-engine') . '</th></tr></thead><tbody>';

        $rows   = $sections;
        $rows[] = ['id' => 0, 'title' => '', 'position' => 0, 'time_limit' => null];

        foreach ($rows as $index => $section) {
            printf(
                '<tr><td><input type="hidden" name="turgee_quiz_sections[%1$d][id]" value="%2$d">'
                . '<input type="text" class="regular-text" name="turgee_quiz_sections[%1$d][title]" value="%3$s" placeholder="%4$s">'
                . '<input type="hidden" name="turgee_quiz_sections[%1$d][time_limit_minutes]" value="%5$s"></td>'
                . '<td>%6$s</td></tr>',
                (int) $index,
                (int) $section['id'],
                esc_attr($section['title']),
                $section['id'] > 0 ? '' : esc_attr__('Add a section…', 'turgor-exam-engine'),
                esc_attr(QuizSettings::secondsToMinutes($section['time_limit'] === null ? null : (string) $section['time_limit'])),
                $section['id'] > 0
                    ? sprintf(
                        '<label><input type="checkbox" name="turgee_quiz_sections[%d][remove]" value="1"><span class="screen-reader-text">%s</span></label>',
                        (int) $index,
                        esc_html__('Remove this section (its questions stay on the paper)', 'turgor-exam-engine')
                    )
                    : ''
            );
        }

        echo '</tbody></table>';

        printf(
            '<p class="description">%s</p></fieldset>',
            esc_html__('Removing a section keeps its questions, in the first section left. The whole paper is timed by the quiz\'s own time limit; for a timer per section, use Exam Mode in Turgor Exam Engine Pro.', 'turgor-exam-engine')
        );
    }

    private static function renderSearch(): void
    {
        printf(
            '<div class="tg-builder__add">'
            . '<label class="screen-reader-text" for="tg-quiz-search">%s</label>'
            . '<input type="search" id="tg-quiz-search" class="regular-text" '
            . 'placeholder="%s" data-tg-quiz-search autocomplete="off">'
            . '</div>'
            . '<div class="tg-builder__results" data-tg-quiz-results aria-live="polite"></div>',
            esc_html__('Search questions', 'turgor-exam-engine'),
            esc_attr__('Search questions by title or text…', 'turgor-exam-engine')
        );
    }

    /**
     * The form that writes a question that never existed before.
     *
     * SAVED WITH THE QUIZ, like everything else in these builders. No AJAX,
     * one Update button, and the question and its placement on the paper land
     * in the same request - so there is no state where the question exists and
     * the quiz does not know about it.
     *
     * IT IS A <details>, CLOSED BY DEFAULT
     *
     * Most visits to this screen are to reorder a paper, not to write a
     * question, and an eight-field form open above the paper makes the common
     * job harder. Closed, it is one line; open, it is the whole composer. It
     * posts either way - a <details> element hides its contents, it does not
     * remove them from the form - which is exactly why present() has to be the
     * thing that decides whether anybody used it.
     */
    private static function renderComposer(int $postId): void
    {
        // A question that failed to save comes back exactly as it was typed,
        // with the form open - the notice says what was wrong, and making
        // somebody type a whole question again to fix one box is the kind of
        // thing that gets a composer abandoned.
        $draft = self::takeDraft($postId);

        printf(
            '<details class="tg-compose"%s><summary class="tg-compose__open">%s</summary>',
            $draft === null ? '' : ' open',
            esc_html__('Write a new question', 'turgor-exam-engine')
        );

        // SAID BEFORE THEY TYPE, not after. A question created here has no
        // LearnDash original, and QuizImporter::placeQuestions clears the
        // paper and re-places only questions that have one.
        // Only where there is a LearnDash import to re-run.
        if (ImportPage::relevant()) {
            printf(
                '<p class="tg-compose__warning">%s</p>',
                esc_html__(
                    'Questions written here belong to this site, not to LearnDash - re-running the quiz import rebuilds only what LearnDash supplies and leaves this one where it is, at the end of the paper.',
                    'turgor-exam-engine'
                )
            );
        }

        QuestionForm::render($draft === null ? QuestionForm::blank() : QuestionForm::fromRaw($draft));

        printf(
            '<p class="tg-compose__note">%s</p>',
            esc_html__(
                'The question is created when you update the quiz, and goes to the end of the paper.',
                'turgor-exam-engine'
            )
        );

        echo '</details>';
    }

    /** Where a composer draft that failed to save waits for the reload. */
    private static function draftKey(int $postId): string
    {
        return 'turgee_quiz_draft_' . $postId . '_' . get_current_user_id();
    }

    /**
     * @param array<string, mixed> $raw
     */
    private static function keepDraft(int $postId, array $raw): void
    {
        set_transient(self::draftKey($postId), $raw, 10 * MINUTE_IN_SECONDS);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function takeDraft(int $postId): ?array
    {
        $key   = self::draftKey($postId);
        $draft = get_transient($key);

        if (! is_array($draft)) {
            return null;
        }

        delete_transient($key);

        return $draft;
    }

    public static function answerRow(int $index): string
    {
        return QuestionForm::answerRow($index);
    }

    /**
     * "Single choice" rather than "single", which is a column value.
     */
    public static function typeName(string $type): string
    {
        return QuestionForm::typeName($type);
    }

    /**
     * @param array{id:int, title:string, type:string, snippet:string} $question
     */
    private static function row(array $question, array $sections = [], int $sectionId = 0): string
    {
        return sprintf(
            '<li class="tg-builder__step" data-tg-builder-step data-id="%1$d">'
            . '<span class="tg-builder__handle" aria-hidden="true">&#8942;&#8942;</span>'
            . '<span class="tg-builder__name">%2$s%3$s%4$s</span>'
            . '<button type="button" class="button-link tg-builder__move" data-tg-q-up aria-label="%10$s" title="%10$s">&uarr;</button>'
            . '<button type="button" class="button-link tg-builder__move" data-tg-q-down aria-label="%11$s" title="%11$s">&darr;</button>'
            . '%9$s'
            . '<a class="tg-builder__edit" href="%7$s" target="_blank" rel="noopener">%8$s</a>'
            . '<button type="button" class="button-link tg-builder__remove" data-tg-builder-remove>%5$s</button>'
            . '<input type="hidden" name="%6$s[]" value="%1$d">'
            . '</li>',
            $question['id'],
            esc_html($question['title']),
            self::typeBadge($question['type']),
            $question['snippet'] === ''
                ? ''
                : '<span class="tg-builder__meta">' . esc_html($question['snippet']) . '</span>',
            esc_html__('Remove', 'turgor-exam-engine'),
            esc_attr(self::FIELD),
            esc_url(QuestionBank::editUrl((int) $question['id'])),
            esc_html__('Edit', 'turgor-exam-engine'),
            $sections === [] ? '' : self::sectionSelect($sections, $sectionId, (int) $question['id']),
            esc_attr__('Move up', 'turgor-exam-engine'),
            esc_attr__('Move down', 'turgor-exam-engine')
        );
    }

    /**
     * Which section a question is in. With no question id it is the hidden
     * template quiz-builder.js clones onto a question added by search.
     *
     * @param list<array{id:int, title:string}> $sections
     */
    private static function sectionSelect(array $sections, int $current, ?int $questionId): string
    {
        $options = '';

        foreach ($sections as $section) {
            $options .= sprintf(
                '<option value="%d"%s>%s</option>',
                $section['id'],
                selected($current, $section['id'], false),
                esc_html($section['title'])
            );
        }

        return $questionId === null
            ? '<select class="tg-builder__section" data-tg-section-template hidden aria-label="'
                . esc_attr__('Section', 'turgor-exam-engine') . '">' . $options . '</select>'
            : sprintf(
                '<select class="tg-builder__section" name="turgee_quiz_question_section[%d]" aria-label="%s">%s</select>',
                $questionId,
                esc_attr__('Section', 'turgor-exam-engine'),
                $options
            );
    }

    /**
     * The type, and whether this engine can mark it.
     *
     * THE WARNING IS THE POINT. A quiz containing one unmarkable question is
     * refused to students entirely - QuizPlayerReadiness counts 14 quizzes in
     * that state - and from the editor that looks like a quiz that will not
     * open, with nothing anywhere explaining it.
     */
    public static function typeBadge(string $type): string
    {
        if ($type === '') {
            return '';
        }

        $markable = QuestionTypes::isAutoGraded($type);

        $note = $markable
            ? ''
            : ' ' . (QuestionTypes::isRealType($type)
                ? __('- this engine cannot mark it, so the quiz will not open', 'turgor-exam-engine')
                : __('- not a recognised question type; this data appears corrupted', 'turgor-exam-engine'));

        return sprintf(
            '<span class="tg-builder__type%s">%s%s</span>',
            $markable ? '' : ' is-unmarkable',
            esc_html(QuestionSearch::snippet(QuestionForm::shortTypeName($type), 40)),
            esc_html($note)
        );
    }

    /**
     * The picker's search, over admin-ajax.
     *
     * A READ, and checked as one: the nonce proves the request came from a
     * builder screen and the capability proves the caller may edit quizzes.
     * Without the second, any logged-in subscriber could enumerate the
     * question bank - including, for a cloze question, the answer key, which
     * is stored inline in the question text.
     */
    public static function handleSearch(): void
    {
        if (! check_ajax_referer(self::SEARCH_ACTION, 'nonce', false)) {
            wp_send_json_error(['message' => 'bad nonce'], 403);
        }

        if (! current_user_can('edit_posts')) {
            wp_send_json_error(['message' => 'not allowed'], 403);
        }

        $term = isset($_POST['term']) ? sanitize_text_field(wp_unslash($_POST['term'])) : '';

        $exclude = isset($_POST['exclude'])
            ? array_map('absint', (array) wp_unslash($_POST['exclude']))
            : [];

        wp_send_json_success(['questions' => self::decorate(QuestionSearch::find($term, $exclude))]);
    }

    /**
     * Adds the markable verdict to search results.
     *
     * Done here rather than in QuestionSearch, which is a reader and has no
     * business knowing what this grader can score. It matters at the moment of
     * CHOOSING: adding one unmarkable question refuses the whole quiz to
     * students, and the editor would otherwise find that out as a quiz that
     * will not open.
     *
     * @param array<int, array{id:int, title:string, type:string, snippet:string}> $questions
     * @return array<int, array<string, mixed>>
     */
    public static function decorate(array $questions): array
    {
        foreach ($questions as $index => $question) {
            $type     = (string) $question['type'];
            $markable = $type !== '' && QuestionTypes::isAutoGraded($type);

            $questions[$index]['markable']   = $markable;
            $questions[$index]['type_label'] = QuestionForm::shortTypeName($type);

            // A question with no title of its own has the start of its text
            // as one; its snippet would only say the same thing again.
            $title = rtrim(trim((string) $question['title']), '.…');

            if ($title !== '' && stripos(trim((string) $question['snippet']), $title) === 0) {
                $questions[$index]['snippet'] = '';
            }

            if ($markable || $type === '') {
                $questions[$index]['warning'] = '';
                continue;
            }

            $questions[$index]['warning'] = QuestionTypes::isRealType($type)
                ? __('- this engine cannot mark it, so the quiz will not open', 'turgor-exam-engine')
                : __('- not a recognised question type; this data appears corrupted', 'turgor-exam-engine');
        }

        return $questions;
    }

    /**
     * Writes the posted order. Every guard repeated - see CourseBuilder::save.
     */
    public static function save(int $postId, WP_Post $post): void
    {
        if (BuilderRequest::isAutosave()) {
            return;
        }

        if ($post->post_type !== Types::quiz()) {
            return;
        }

        if (! current_user_can('edit_post', $postId)) {
            return;
        }

        $nonce = isset($_POST[self::NONCE]) ? sanitize_key(wp_unslash($_POST[self::NONCE])) : '';

        if ($nonce === '' || wp_verify_nonce($nonce, self::NONCE) === false) {
            return;
        }

        // ABSENT IS NOT EMPTY. Quick Edit and a bulk status change save the
        // post without drawing this metabox; reading that as "remove every
        // question" would empty a quiz by publishing it. The real form always
        // posts this key - render() emits a 0 sentinel - so absent means
        // "not the metabox", never "no questions".
        if (! isset($_POST[self::FIELD])) {
            return;
        }

        // Created here and not in render(): this is a POST, past the nonce and
        // the capability check, and a GET that writes rows is a row for every
        // quiz anybody ever previewed.
        $quizId = QuizStructure::ensureQuizForPost($postId);

        if ($quizId <= 0) {
            set_transient(self::NOTICE . $postId, [
                __(
                    'This quiz belongs to LearnDash and has not been imported, so its questions were not saved. Run the quiz import first.',
                    'turgor-exam-engine'
                ),
            ], 60);

            return;
        }

        // The settings fieldset. Every value is a number or blank (time
        // limit, pass mark, attempts, questions per page) and
        // QuizSettings::setOwnValue() validates each one again before it is
        // stored; of the use-default boxes only the keys are used.
        $settings = isset($_POST['turgee_quiz_settings']) && is_array($_POST['turgee_quiz_settings'])
            ? array_filter(map_deep(wp_unslash($_POST['turgee_quiz_settings']), 'sanitize_text_field'), 'is_string')
            : null;

        $usesDefault = isset($_POST['turgee_quiz_settings_use_default'])
            ? (array) map_deep(wp_unslash($_POST['turgee_quiz_settings_use_default']), 'sanitize_key')
            : [];

        $problems = self::saveSettings(
            $quizId,
            $settings,
            $usesDefault,
            isset($_POST['turgee_quiz_randomize_questions']),
            isset($_POST['turgee_quiz_randomize_answers'])
        );

        // Same gate as the shuffle flags: only when the settings fieldset
        // was on the form, so a Quick Edit cannot switch it off.
        if ($settings !== null) {
            QuizStructure::setOpenToAll($quizId, isset($_POST['turgee_quiz_open_to_all']));

            $opensAt  = isset($_POST['turgee_quiz_opens_at']) ? QuizWindow::localToUtc(sanitize_text_field(wp_unslash($_POST['turgee_quiz_opens_at']))) : null;
            $closesAt = isset($_POST['turgee_quiz_closes_at']) ? QuizWindow::localToUtc(sanitize_text_field(wp_unslash($_POST['turgee_quiz_closes_at']))) : null;

            try {
                QuizWindow::set($quizId, $opensAt, $closesAt);
            } catch (\InvalidArgumentException $e) {
                $problems[] = __('The quiz must close after it opens, so the opening and closing times were not saved.', 'turgor-exam-engine');
            }

            if (isset($_POST['turgee_quiz_review_policy'])) {
                $policy = sanitize_key(wp_unslash($_POST['turgee_quiz_review_policy']));

                ReviewPolicy::setOwn($quizId, $policy === '' ? null : $policy);
            }

            QuizStructure::setNegativeMarking(
                $quizId,
                isset($_POST['turgee_quiz_negative_marking']),
                isset($_POST['turgee_quiz_negative_rate'])
                    ? (float) sanitize_text_field(wp_unslash($_POST['turgee_quiz_negative_rate'])) / 100
                    : 0.0
            );
        }

        // After the sections, so a pool can point at a section saved just now.
        // Only when the pools box was on the form: a Quick Edit must not clear them.
        if (isset($_POST['turgee_quiz_pools_posted'])) {
            $problems = array_merge($problems, self::savePools(
                $quizId,
                isset($_POST['turgee_quiz_pools']) && is_array($_POST['turgee_quiz_pools'])
                    ? map_deep(wp_unslash($_POST['turgee_quiz_pools']), 'sanitize_text_field')
                    : []
            ));
        }

        if (isset($_POST['turgee_quiz_sections_posted'])) {
            $problems = array_merge($problems, self::saveSections(
                $quizId,
                isset($_POST['turgee_quiz_sections']) && is_array($_POST['turgee_quiz_sections'])
                    ? map_deep(wp_unslash($_POST['turgee_quiz_sections']), 'sanitize_text_field')
                    : []
            ));
        }

        $ids = array_map('absint', (array) wp_unslash($_POST[self::FIELD]));

        // Only the "write a question" field, not the whole of $_POST. It is
        // sanitized field by field where it is parsed: QuestionDraft::
        // fromRequest() runs every value through sanitize_text_field()/
        // sanitize_key()/wp_kses_post().
        //
        // Importing a whole paper from a spreadsheet is Turgor Exam Engine
        // Pro's Quiz Toolkit; this plugin writes questions one at a time.
        $request = [];

        if (isset($_POST[QuestionDraft::FIELD]) && is_array($_POST[QuestionDraft::FIELD])) {
            $request[QuestionDraft::FIELD] = map_deep(wp_unslash($_POST[QuestionDraft::FIELD]), 'wp_kses_post');
        }

        // WRITTEN BEFORE THE PAPER IS, so the new question can go on it in the
        // same save. If creating it fails, the reordering the editor also did
        // still lands - losing both because one was wrong would be punishing
        // them twice for one mistake.
        if (QuestionDraft::present($request)) {
            try {
                $ids[] = QuestionWriter::create(QuestionDraft::fromRequest($request));
            } catch (Throwable $e) {
                $problems[] = $e->getMessage();
                self::keepDraft($postId, (array) $request[QuestionDraft::FIELD]);
            }
        }

        try {
            QuizStructure::setQuestions($quizId, $ids);

            if (isset($_POST['turgee_quiz_question_section']) && is_array($_POST['turgee_quiz_question_section'])) {
                $assignments = [];

                foreach (array_map('absint', (array) wp_unslash($_POST['turgee_quiz_question_section'])) as $questionId => $sectionId) {
                    $assignments[absint($questionId)] = absint($sectionId);
                }

                QuizStructure::assignSections($quizId, $assignments);
            }
        } catch (Throwable $e) {
            $problems[] = $e->getMessage();
        }

        if ($problems !== []) {
            set_transient(self::NOTICE . $postId, $problems, 60);
        }

        // This is the one edit path PaperReader's own cache does not just
        // wait out - see PaperReader::quizSkeleton()'s docblock for why
        // that is a deliberate, documented boundary rather than every
        // write path in the codebase being chased down.
        PaperReader::forgetQuiz($quizId);
    }

    /**
     * @param array<int|string, mixed> $posted turgee_quiz_sections, in screen order.
     * @return list<string> What could not be saved.
     */
    /**
     * @param array<int, mixed> $posted
     * @return string[] Problems to show; empty when saved.
     */
    private static function savePools(int $quizId, array $posted): array
    {
        $pools = [];

        foreach ($posted as $row) {
            if (! is_array($row)) {
                continue;
            }

            $pools[] = [
                'section_id'  => absint($row['section_id'] ?? 0),
                'category_id' => absint($row['category_id'] ?? 0),
                'pick_count'  => absint($row['pick_count'] ?? 0),
            ];
        }

        try {
            QuizPool::save($quizId, $pools);
        } catch (\InvalidArgumentException $e) {
            return [sprintf(
                /* translators: %s: the problem */
                __('Random questions were not saved: %s', 'turgor-exam-engine'),
                $e->getMessage()
            )];
        }

        PaperReader::forgetQuiz($quizId);

        return [];
    }

    /**
     * "Random questions": a section that draws N questions from one category of
     * the bank, a different paper for every student (Write\QuizPool).
     *
     * @param list<array{id:int, title:string, position:int, time_limit:?int}> $sections
     */
    private static function renderPools(int $quizId, array $sections): void
    {
        $categories = QuestionCategories::all();
        $pools      = QuizPool::forQuiz($quizId);
        $pools[]    = ['section_id' => 0, 'category_id' => 0, 'pick_count' => 0];

        echo '<fieldset class="tg-quiz-settings tg-quiz-pools"><legend>' . esc_html__('Random questions', 'turgor-exam-engine') . '</legend>';
        echo '<p class="description">' . esc_html__('Instead of placing questions by hand, a section can draw a number of questions at random from one category of the question bank. Every student gets a different paper. A section that draws replaces the questions placed in it. If the category has fewer questions than you ask for, every one of them is used.', 'turgor-exam-engine') . '</p>';
        echo '<input type="hidden" name="turgee_quiz_pools_posted" value="1">';

        foreach ($pools as $index => $pool) {
            $sectionOptions = '<option value="0"' . selected($pool['section_id'], 0, false) . '>' . esc_html__('Whole paper (no section)', 'turgor-exam-engine') . '</option>';

            foreach ($sections as $section) {
                $sectionOptions .= sprintf(
                    '<option value="%d"%s>%s</option>',
                    (int) $section['id'],
                    selected($pool['section_id'], (int) $section['id'], false),
                    esc_html($section['title'])
                );
            }

            $categoryOptions = '<option value="0">' . esc_html__('No random questions', 'turgor-exam-engine') . '</option>';

            foreach ($categories as $id => $name) {
                $categoryOptions .= sprintf('<option value="%d"%s>%s</option>', (int) $id, selected($pool['category_id'], (int) $id, false), esc_html($name));
            }

            $note = '';

            if ($pool['category_id'] > 0) {
                $available = QuizPool::available($quizId, $pool['category_id']);
                $note      = $available < $pool['pick_count']
                    ? sprintf(
                        /* translators: 1: questions available, 2: questions asked for */
                        __('Only %1$d questions are available, so students get %1$d, not %2$d.', 'turgor-exam-engine'),
                        $available,
                        $pool['pick_count']
                    )
                    : sprintf(
                        /* translators: %d: questions available in the category */
                        __('%d available.', 'turgor-exam-engine'),
                        $available
                    );
            }

            printf(
                '<p class="tg-quiz-settings__row"><label>%1$s <select name="turgee_quiz_pools[%2$d][category_id]">%3$s</select></label> '
                . '<label>%4$s <input type="number" min="0" max="500" class="small-text" name="turgee_quiz_pools[%2$d][pick_count]" value="%5$s"></label> '
                . '<label>%6$s <select name="turgee_quiz_pools[%2$d][section_id]">%7$s</select></label> '
                . '<span class="description">%8$s</span></p>',
                esc_html__('Draw from', 'turgor-exam-engine'),
                (int) $index,
                $categoryOptions, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_html() and selected() above
                esc_html__('how many', 'turgor-exam-engine'),
                $pool['pick_count'] > 0 ? (int) $pool['pick_count'] : '',
                esc_html__('into', 'turgor-exam-engine'),
                $sectionOptions, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_html() and selected() above
                esc_html($note)
            );
        }

        echo '</fieldset>';
    }

    private static function saveSections(int $quizId, array $posted): array
    {
        $rows     = [];
        $problems = [];

        foreach ($posted as $row) {
            if (! is_array($row)) {
                continue;
            }

            $limit = null;
            $raw   = trim((string) ($row['time_limit_minutes'] ?? ''));

            if ($raw !== '') {
                try {
                    $clean = QuizSettings::clean('time_limit', QuizSettings::minutesToSeconds($raw));
                    $limit = $clean === null ? null : (int) $clean;
                } catch (\InvalidArgumentException $e) {
                    $problems[] = sprintf(
                        /* translators: 1: section title, 2: the problem */
                        __('Section "%1$s": %2$s', 'turgor-exam-engine'),
                        (string) ($row['title'] ?? ''),
                        $e->getMessage()
                    );
                }
            }

            $rows[] = [
                'id'         => absint($row['id'] ?? 0),
                'title'      => (string) ($row['title'] ?? ''),
                'time_limit' => $limit,
                'remove'     => ! empty($row['remove']),
            ];
        }

        try {
            QuizStructure::saveSections($quizId, $rows);
        } catch (Throwable $e) {
            $problems[] = $e->getMessage();
        }

        return $problems;
    }

    /**
     * The four settings' override flags and own values, from renderSettings()'s
     * fields.
     *
     * ABSENT MEANS THE SECTION WAS NEVER POSTED, NOT "CLEAR EVERYTHING"
     *
     * Same rule save() already applies to the questions FIELD: a request
     * with no turgee_quiz_settings key (Quick Edit, a client that only
     * reorders questions) leaves every setting exactly as it was, rather
     * than blanking it out because a section nobody sent was "empty".
     *
     * THE FLAG DECIDES; THE VALUE FIELD IS NEVER DISABLED
     *
     * A ticked box means "ignore my own value, follow the site default" -
     * setOwnValue() is skipped entirely while it's ticked, so whatever this
     * quiz's own column already held survives untouched (the design's own
     * "unlosable" rule) even though the same request also posted a value
     * for that field, dimmed by JS but not HTML-disabled.
     *
     * @param array<string, string>|null $values      turgee_quiz_settings, or null when the section was not posted
     * @param array<string, string>      $usesDefault turgee_quiz_settings_use_default (only its keys matter)
     * @return list<string> What could not be saved, for the notice.
     */
    private static function saveSettings(
        int $quizId,
        ?array $values,
        array $usesDefault,
        bool $randomizeQuestions,
        bool $randomizeAnswers
    ): array {
        if ($values === null) {
            return [];
        }

        // The form posts minutes; anything older posts seconds as time_limit.
        if (isset($values['time_limit_minutes'])) {
            $values['time_limit'] = QuizSettings::minutesToSeconds((string) $values['time_limit_minutes']);
        }

        $problems = [];

        foreach (QuizSettings::MANAGED_SETTINGS as $setting) {
            $followsDefault = isset($usesDefault[$setting]);

            QuizSettings::setUsesDefault($quizId, $setting, $followsDefault);

            if ($followsDefault) {
                continue;
            }

            try {
                $clean = QuizSettings::clean($setting, isset($values[$setting]) ? (string) $values[$setting] : '');
            } catch (\InvalidArgumentException $e) {
                // The old value stays rather than a coerced one replacing it.
                $problems[] = $e->getMessage();
                continue;
            }

            QuizSettings::setOwnValue($quizId, $setting, $clean);
        }

        QuizStructure::setRandomization($quizId, $randomizeQuestions, $randomizeAnswers);

        return $problems;
    }

    /**
     * Says what the save could not do.
     *
     * THIS DID NOT EXIST. save() has always written an error transient on a
     * failed write and nothing has ever read it, so a quiz whose paper would
     * not save said so to no one: the editor saw an ordinary "Post updated"
     * and a paper that had not changed.
     */
    public static function notice(): void
    {
        $post = get_post();

        if (! $post instanceof WP_Post || $post->post_type !== Types::quiz()) {
            return;
        }

        $messages = get_transient(self::NOTICE . (int) $post->ID);

        if (! is_array($messages) || $messages === []) {
            return;
        }

        delete_transient(self::NOTICE . (int) $post->ID);

        echo '<div class="notice notice-error"><p>'
            . esc_html__('The quiz was saved, but:', 'turgor-exam-engine')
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
