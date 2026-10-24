<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Content\SignIn;
use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Access\FreeCourseAccess;
use Turgor\LMS\Api\Routes;
use Turgor\LMS\Read\CourseOutline;
use Turgor\LMS\Read\QuizReader;
use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Score\QuestionTypes;
use Turgor\LMS\Write\QuizAttempt;
use Turgor\LMS\Write\QuizSettings;
use Turgor\LMS\Write\QuizWindow;

/**
 * The thing that was missing: somewhere a student can actually sit a quiz.
 *
 * WHAT THIS CLOSES
 *
 * Everything behind a quiz has been built and tested - the grader, the
 * negative marking, the attempt allowance, the server-stamped clock, the paper
 * reader that withholds the answer key, and five REST routes putting all of it
 * on the wire. None of it was reachable. No page on this site shows a
 * question, takes an answer and submits it, so the whole flow existed and
 * nobody could start it, and LearnDash was still doing the one job the
 * replacement could not.
 *
 * THE PAPER IS NOT RENDERED HERE, AND THAT IS THE CENTRAL DECISION
 *
 * The obvious build renders the questions server-side into the page. It would
 * be simpler, it would work without JavaScript, and it would be wrong on this
 * site: a page carrying one student's paper is a page a caching layer will
 * hand to the next student. Every WordPress cache worth the name stores the
 * HTML of a URL, and a quiz is one URL. The bug would not show up in testing,
 * because a cache does not run in testing.
 *
 * So the page carries a shell - identical for every student, safe to cache,
 * and empty of anything about anybody - and the paper arrives over an
 * authenticated request that no cache sits in front of. It is also why
 * DONOTCACHEPAGE is defined when the player renders: the shell holds a nonce,
 * and a cached nonce is a 403 on the student's first tap.
 *
 * The consequence is that the player needs JavaScript, which is stated in the
 * markup rather than left to be discovered.
 *
 * ONE QUIZ ENGINE, TWO CLIENTS
 *
 * The website talks to the same five turgee/v1 quiz routes an app can use. Not
 * economy - correctness. LearnDash's app integration and its web quiz are
 * different code paths, which is exactly how this site ended up with scores
 * computed on the phone and posted up as a claim. One grader with two clients
 * cannot drift; two graders always will.
 *
 * WHAT THIS CLASS DECIDES, AND WHAT THE SCRIPT DECIDES
 *
 * Everything that can be wrong is decided here, in PHP, under test: whether
 * the player renders at all, what the student is told when it will not, and
 * what the boot payload contains. The script is left with drawing and
 * sequencing. Same split as Elementor\SuppliedWidget, and for the same reason -
 * the part the suite cannot exercise is kept too small to hide a decision in.
 */
final class QuizPlayer
{
    /** Ready to sit. The only state that draws a player. */
    public const READY = 'ready';

    /** Signed out. Not an error - the commonest first visit there is. */
    public const GUEST = 'guest';

    /** Signed in, but this course is not theirs. */
    public const LOCKED = 'locked';

    /** Out of attempts, and holding no open paper to resume. */
    public const EXHAUSTED = 'exhausted';

    /** The quiz has a window and it has not opened yet. */
    public const NOT_OPEN = 'not_open';

    /** The quiz has a window and it has closed. */
    public const CLOSED = 'closed';

    /** A quiz post with no imported quiz behind it. */
    public const NOT_IMPORTED = 'not_imported';

    /**
     * The paper carries a question this engine cannot mark.
     *
     * NOT A LIMITATION BEING HIDDEN - A ZERO BEING REFUSED.
     *
     * submit() grades every question on the paper, and isCorrect() marks by
     * comparing answer positions. A free-text question has no positions, so it
     * is marked wrong, every time, for everybody. That has been true since
     * submit() was written and has never mattered, because nothing could reach
     * it; the player is what makes it reachable.
     *
     * Letting a student sit the paper anyway would mean handing them a mark
     * that is wrong in a way they cannot see and cannot appeal. Refusing the
     * quiz is worse for them today and honest, and it is visible - the Tools
     * page counts these, so the size of the problem is a number rather than a
     * surprise. See Score\QuestionTypes.
     */
    public const UNSUPPORTED = 'unsupported';

    /**
     * The whole decision, as data, before any HTML exists.
     *
     * ORDER IS LOAD-BEARING
     *
     * The two site-level facts come first, because they hold regardless of who
     * is looking. A quiz that was never imported and an API not serving the
     * routes both mean "this does not work here", and asking a signed-out
     * visitor to sign in - only to show them that afterwards - wastes their
     * time and tells them something false about why.
     *
     * Then the two about the person: signed in, then entitled. GUEST before
     * LOCKED because access for a signed-out visitor is trivially false, and
     * "you are not enrolled on this course" is a poor way to say "please sign
     * in".
     *
     * The allowance is last, because it is the only one that needs to know
     * anything about their history.
     *
     * @return array{state:string, quiz_id:int|null, open_attempt:int|null,
     *               used:int, max:int|null, unsupported:string[]}
     */
    public static function state(int $quizPostId, int $userId): array
    {
        $blank = [
            'state'        => self::NOT_IMPORTED,
            'quiz_id'      => null,
            'open_attempt' => null,
            'used'         => 0,
            'max'          => null,
            'unsupported'  => [],
        ];

        if ($quizPostId <= 0) {
            return $blank;
        }

        $quizId = QuizReader::internalIdForPost($quizPostId);

        if ($quizId === null) {
            return $blank;
        }

        // Before anything about the person. A paper this engine cannot mark is
        // unsittable by everybody, so telling one student to sign in first and
        // showing them this afterwards would waste the only step they can take.
        $unsupported = QuestionTypes::unsupportedOn($quizId);

        if ($unsupported !== []) {
            return array_merge($blank, [
                'state'       => self::UNSUPPORTED,
                'quiz_id'     => $quizId,
                'unsupported' => $unsupported,
            ]);
        }

        if ($userId <= 0) {
            return array_merge($blank, ['state' => self::GUEST, 'quiz_id' => $quizId]);
        }

        if (! CourseAccess::userCanReadStep($userId, $quizPostId)) {
            return array_merge($blank, ['state' => self::LOCKED, 'quiz_id' => $quizId]);
        }

        FreeCourseAccess::recordOpen($userId, $quizPostId);

        // The SAME question start() is going to answer, asked of the same
        // method, so the button and the endpoint cannot disagree about whether
        // there is an attempt left.
        $availability = QuizAttempt::availability($userId, $quizId);

        $state = $availability['can_sit'] ? self::READY : self::EXHAUSTED;

        // Outside the window is a different reason from running out of attempts,
        // and the student needs to be told which: one means come back at a time,
        // the other means nothing will help.
        if ($availability['window'] === QuizWindow::NOT_OPEN) {
            $state = self::NOT_OPEN;
        } elseif ($availability['window'] === QuizWindow::CLOSED && ! $availability['can_sit']) {
            $state = self::CLOSED;
        }

        return [
            'state'        => $state,
            'quiz_id'      => $quizId,
            'open_attempt' => $availability['open_attempt'],
            'used'         => $availability['used'],
            'max'          => $availability['max'],
            'unsupported'  => [],
            'opens_at'     => $availability['opens_at'],
            'closes_at'    => $availability['closes_at'],
        ];
    }

    /**
     * @param int $userId 0 for a signed-out visitor.
     */
    public static function html(int $quizPostId, int $userId): string
    {
        if ($quizPostId <= 0) {
            return '';
        }

        $state = self::state($quizPostId, $userId);

        if ($state['state'] !== self::READY) {
            return self::notice($state, $quizPostId);
        }

        // The shell is about to carry a nonce, which is per-user and expires.
        // Serving a cached one is a 403 on the student's first tap, and this
        // constant is what every major WordPress cache reads to be told not to.
        if (! defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the standard constant page-caching plugins read; it only works under this exact name
        }

        // Boot data in an attribute rather than an inline script: a quiz can be
        // placed by shortcode inside a builder that moves markup around, and an
        // attribute travels with its element. wp_json_encode escapes for JSON,
        // esc_attr for HTML, and between them that is the whole story.
        $boot = wp_json_encode(self::bootData($state, $quizPostId, $userId));

        // The wrapper is static and present at load; the question text
        // inside it arrives later, written by quiz-player.js from the boot
        // payload above. Same 'turgee_lms_protect_content' filter as
        // LessonPage::protect(), answered by Turgor Exam Engine Pro.
        $protected = (bool) apply_filters('turgee_lms_protect_content', false, $userId);

        return sprintf(
            '<div class="tg-quiz%s" data-tg-quiz="%s">%s%s</div>',
            $protected ? ' tg-protected' : '',
            esc_attr($boot === false ? '{}' : $boot),

            // Replaced by the script the moment it runs, so this is only ever
            // seen while the script loads - or for ever, if it fails to.
            '<div class="tg-quiz__boot">' . esc_html__('Loading quiz…', 'turgor-exam-engine') . '</div>',

            '<noscript><div class="tg-quiz__notice">'
            . esc_html__(
                'This quiz needs JavaScript. Please turn it on and reload the page.',
                'turgor-exam-engine'
            )
            . '</div></noscript>'
        );
    }

    /**
     * Everything the script is allowed to start with.
     *
     * NO QUESTIONS, NO ANSWERS, NO KEY. The paper is fetched per attempt over
     * an authenticated request; putting any part of it here would put it in
     * the page HTML, which is the one place it must never be - see the class
     * docblock on caching, and PaperReader on the four ways a key leaks.
     *
     * The attempt counts ARE here, because a student deciding whether to start
     * needs to know it is their last go before they use it up. Time limit,
     * pass mark and question count joined them for the same reason - the site owner,
     * directly, after the intro screen was found to show nothing but a bare
     * Start button: a student choosing whether to begin a 50-question, timed,
     * negatively-marked paper is choosing blind without them. None of the
     * three touches the paper itself - see the class docblock on why the
     * paper never does - they are facts about the quiz's SHAPE, not its
     * content.
     *
     * @param array{state:string, quiz_id:int|null, open_attempt:int|null, used:int, max:int|null} $state
     * @return array<string, mixed>
     */
    public static function bootData(array $state, int $quizPostId, int $userId = 0): array
    {
        $quizId = (int) ($state['quiz_id'] ?? 0);

        return [
            'quizPostId'      => $quizPostId,
            'title'           => (string) get_the_title($quizPostId),
            'root'            => esc_url_raw(rest_url(Routes::NAMESPACE)),
            'nonce'           => wp_create_nonce('wp_rest'),
            'openAttempt'     => $state['open_attempt'],
            'attemptsUsed'    => $state['used'],
            'attemptsMax'     => $state['max'],
            'timeLimit'       => self::effectiveInt($quizId, 'time_limit'),
            'passingPercent'  => self::effectiveFloat($quizId, 'passing_percent'),
            'questionCount'   => $quizId > 0 ? QuizReader::questionCount($quizId) : 0,
            'negativeRate'    => self::negativeRate($quizId),

            'reportReasons'   => self::reportReasons(),

            'nav'             => self::nav($quizPostId, $userId),

            'strings'         => self::strings(),
        ];
    }

    /**
     * Where a student goes after the paper: back to the course, and on to
     * whatever comes next in it.
     *
     * The quiz page carries no step chrome of its own, so without this the
     * result screen is a dead end - a score, and no way to carry on.
     *
     * TITLES AND ADDRESSES OF STEPS THE STUDENT MAY ALREADY SEE IN THE
     * SYLLABUS. Nothing about the paper, so it passes the test bootData()
     * applies to everything added here. Empty for a quiz that is in no course
     * (an open mock test), which has nowhere to send anyone.
     *
     * @return array{course: array{url: string, title: string}|null, next: array{url: string, label: string, title: string}|null}
     */
    private static function nav(int $quizPostId, int $userId): array
    {
        $none = ['course' => null, 'next' => null];

        if ($userId <= 0) {
            return $none;
        }

        $courseId = (int) CourseAccess::courseIdForUserStep($userId, $quizPostId);

        if ($courseId <= 0) {
            return $none;
        }

        $around = CourseOutline::around($courseId, $quizPostId);
        $next   = null;

        if ($around['next'] !== null) {
            $type = (string) ($around['next']['type'] ?? 'lesson');
            $next = [
                'url'   => (string) get_permalink((int) $around['next']['id']),
                'label' => StepChrome::directionLabel('next', $type),
                'title' => (string) $around['next']['title'],
            ];
        }

        return [
            'course' => [
                'url'   => (string) get_permalink($courseId),
                'title' => (string) get_the_title($courseId),
            ],
            'next'   => $next,
        ];
    }

    /**
     * The reasons a student can pick from when reporting a question in the
     * review - and, by being empty, whether that control is drawn at all.
     *
     * THE ONE SWITCH FOR A FEATURE WHOSE UI CANNOT MOVE. Reporting a question
     * is a Turgor Exam Engine Pro feature, and everything behind it - the writer, the
     * reader, the REST route, the admin queue - is in that plugin. The
     * CONTROL is not, because it is drawn inside quiz-player.js's own review,
     * which is this plugin's file and cannot be split across two. So the
     * markup ships here, inert: the player draws nothing when it has no
     * reasons, so an empty list is the whole of "off" and there is no second
     * flag to keep in step with this one.
     *
     * EMPTY IS ALSO THE HONEST DEFAULT for a site that has Pro but has
     * filtered every reason away through turgee_lms_report_reasons - a select
     * with no options above a Send button that always fails is worse than no
     * control at all.
     *
     * NOT PART OF THE PAPER, so this is safe to put in the boot payload at
     * all: it is the same fixed list on every quiz on the site, says nothing
     * about this quiz's content, and carries no part of the answer key. See
     * bootData()'s own docblock for why that test has to be applied to
     * everything added here.
     *
     * A LIST, NOT AN OBJECT. Key order in a JSON object is not something to
     * rely on once it has been through a parser, and the first reason is the
     * one the player preselects - so "the marked answer is wrong", the reason
     * the control mostly exists for, would sometimes not be it.
     *
     * @return array<int, array{value: string, label: string}>
     */
    private static function reportReasons(): array
    {
        /**
         * Filters the reasons offered when reporting a quiz question.
         *
         * Turgor Exam Engine Pro answers this. Empty here, which is what keeps the
         * report control out of a Free install's review entirely.
         *
         * @param array<int, array{value: string, label: string}> $reasons
         */
        $reasons = (array) apply_filters('turgee_lms_quiz_report_reasons', []);

        // Anything malformed is dropped rather than passed to the player,
        // which would put an <option> with an undefined value in front of a
        // student. A listener that returns nonsense gets no control, not a
        // broken one.
        return array_values(array_filter(
            $reasons,
            static fn ($reason): bool => is_array($reason)
                && isset($reason['value'], $reason['label'])
        ));
    }

    /**
     * Same reasoning as PaperReader's own effectiveInt()/effectiveFloat() -
     * read through QuizSettings::effective() rather than the raw column, so
     * a quiz using the site default shows the value actually applied. Kept
     * as a second, thin copy rather than sharing PaperReader's private
     * methods: this class has no attempt to key off, only a quiz ID, and
     * introducing a dependency between the two just to save four lines is
     * the kind of coupling that outlives the reason for it.
     */
    /**
     * The share of a question's marks a wrong answer costs, or null when the
     * quiz does not mark negatively.
     *
     * A fact about the quiz's SHAPE, not its content, so it may sit in the
     * boot payload beside the time limit and pass mark. It belongs on the
     * intro screen: a student choosing whether to begin a paper in which
     * guessing costs marks should know that BEFORE the clock starts, not
     * find it in the header of a running attempt.
     */
    private static function negativeRate(int $quizId): ?float
    {
        if ($quizId <= 0) {
            return null;
        }

        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT negative_marking, negative_rate FROM %i WHERE id = %d',
            Tables::quizzes(),
            $quizId
        ));

        if ($row === null || (int) $row->negative_marking !== 1 || (float) $row->negative_rate <= 0) {
            return null;
        }

        return (float) $row->negative_rate;
    }

    private static function effectiveInt(int $quizId, string $setting): ?int
    {
        if ($quizId <= 0) {
            return null;
        }

        $value = QuizSettings::effective($quizId, $setting);

        return $value === null ? null : (int) $value;
    }

    private static function effectiveFloat(int $quizId, string $setting): ?float
    {
        if ($quizId <= 0) {
            return null;
        }

        $value = QuizSettings::effective($quizId, $setting);

        return $value === null ? null : (float) $value;
    }

    /**
     * A block of text where the player would have been.
     *
     * Never an empty div. A gap in a layout reads as a rendering fault and
     * sends a customer to support with "the quiz page is broken"; a sentence
     * naming which of five things happened sends them to the right place, or
     * settles it without them writing at all.
     *
     * @param array{state:string, used:int, max:int|null} $state
     */
    /** A stored UTC time as the site's own date and time. */
    private static function when(string $utc): string
    {
        return wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) strtotime($utc . ' UTC'));
    }

    private static function notice(array $state, int $quizPostId): string
    {
        $body = match ($state['state']) {
            self::GUEST => sprintf(
                '%s %s',
                esc_html__('Please sign in to take this quiz.', 'turgor-exam-engine'),
                SignIn::link(__('Sign in', 'turgor-exam-engine'), (string) get_permalink($quizPostId), 'tg-quiz__signin')
            ),

            self::LOCKED => CourseAccess::courseIdsForStep($quizPostId) === []
                ? esc_html__('This quiz is not open to students yet.', 'turgor-exam-engine')
                : esc_html__('This quiz is part of a course you are not enrolled on.', 'turgor-exam-engine'),

            self::NOT_OPEN => esc_html(
                $state['opens_at'] === null
                    ? __('This quiz has not opened yet.', 'turgor-exam-engine')
                    : sprintf(
                        /* translators: %s: date and time the quiz opens */
                        __('This quiz opens on %s.', 'turgor-exam-engine'),
                        self::when((string) $state['opens_at'])
                    )
            ),

            self::CLOSED => esc_html(
                $state['closes_at'] === null
                    ? __('This quiz has closed.', 'turgor-exam-engine')
                    : sprintf(
                        /* translators: %s: date and time the quiz closed */
                        __('This quiz closed on %s.', 'turgor-exam-engine'),
                        self::when((string) $state['closes_at'])
                    )
            ),

            self::EXHAUSTED => esc_html(
                $state['max'] === null
                    ? __('You have no attempts left at this quiz.', 'turgor-exam-engine')
                    : sprintf(
                        /* translators: %d: the number of attempts permitted */
                        _n(
                            'You have used your %d permitted attempt at this quiz.',
                            'You have used all %d permitted attempts at this quiz.',
                            $state['max'],
                            'turgor-exam-engine'
                        ),
                        $state['max']
                    )
            ),

            // Deliberately says nothing about question types. To a student
            // "this quiz contains a free_answer question" is jargon about our
            // internals; what they need is that it is not them, it is us, and
            // that somebody knows. The Tools page names the types.
            self::UNSUPPORTED => esc_html__(
                'This quiz cannot be taken online yet. Please contact us and we will sort it out.',
                'turgor-exam-engine'
            ),

            // A quiz post with no imported quiz behind it. What happened is a
            // fact about the install, not something a student can act on.
            default => esc_html__('This quiz is not available at the moment.', 'turgor-exam-engine'),
        };

        return sprintf(
            '<div class="tg-quiz tg-quiz--%s"><div class="tg-quiz__notice">%s</div></div>',
            esc_attr(str_replace('_', '-', $state['state'])),
            $body
        );
    }

    /**
     * Every string the script can put on screen.
     *
     * Here rather than in the JavaScript so the player is translatable at all -
     * a string baked into a .js file is invisible to WordPress's translation
     * tooling, and this is the one screen on the site a student reads under
     * time pressure.
     *
     * @return array<string, string>
     */
    private static function strings(): array
    {
        return [
            'start'        => __('Start quiz', 'turgor-exam-engine'),

            /* translators: 1: the attempt about to be taken, 2: attempts permitted */
            'attempt'      => __('Attempt %1$s of %2$s', 'turgor-exam-engine'),
            'resume'       => __('Resume quiz', 'turgor-exam-engine'),
            'next'         => __('Next', 'turgor-exam-engine'),
            'previous'     => __('Previous', 'turgor-exam-engine'),
            'submit'       => __('Submit quiz', 'turgor-exam-engine'),
            // Only the fallback for a browser with no <dialog>; the dialog
            // itself says it in submitHeading, answered and submitFinal.
            'confirm'      => __('Submit this quiz now? You cannot change your answers afterwards.', 'turgor-exam-engine'),
            'submitHeading' => __('Submit this quiz?', 'turgor-exam-engine'),
            'submitFinal'  => __('You cannot change your answers afterwards.', 'turgor-exam-engine'),
            'keepGoing'    => __('Keep going', 'turgor-exam-engine'),

            // The question palette and flags (the student's own notes, kept in
            // their browser - never part of the paper).
            'questionsNav' => __('Questions', 'turgor-exam-engine'),
            'paletteKey'   => __('Filled = answered. A flag marks a question you want to come back to.', 'turgor-exam-engine'),
            'flag'         => __('Flag for review', 'turgor-exam-engine'),
            'flagged'      => __('Flagged', 'turgor-exam-engine'),
            /* translators: %s: the question's number */
            'goToQuestion' => __('Go to question %s', 'turgor-exam-engine'),
            'qAnswered'    => __('answered', 'turgor-exam-engine'),
            'qUnanswered'  => __('not answered', 'turgor-exam-engine'),
            'qFlagged'     => __('flagged', 'turgor-exam-engine'),

            // Reading aids, the essay counter, and the review's filters.
            'tools'        => __('Reading options', 'turgor-exam-engine'),
            'smaller'      => __('Smaller text', 'turgor-exam-engine'),
            'larger'       => __('Larger text', 'turgor-exam-engine'),
            'contrast'     => __('High contrast', 'turgor-exam-engine'),
            'focusMode'    => __('Focus mode', 'turgor-exam-engine'),
            'shortcuts'    => __('Shortcuts: 1-9 choose an answer, N next page, P previous page, F flag.', 'turgor-exam-engine'),
            'wordOne'      => __('1 word', 'turgor-exam-engine'),
            /* translators: %s: how many words an essay answer has so far */
            'words'        => __('%s words', 'turgor-exam-engine'),
            'filterLabel'  => __('Show these questions', 'turgor-exam-engine'),
            'filterAll'    => __('All', 'turgor-exam-engine'),
            'bySection'    => __('Score by section', 'turgor-exam-engine'),
            'flaggedOne'   => __('1 question is flagged for review.', 'turgor-exam-engine'),
            /* translators: %s: how many questions are flagged (always more than one) */
            'flaggedMany'  => __('%s questions are flagged for review.', 'turgor-exam-engine'),
            'unansweredOne' => __('1 question is still unanswered.', 'turgor-exam-engine'),
            /* translators: %s: how many questions are unanswered (always more than one) */
            'unanswered'   => __('%s questions are still unanswered.', 'turgor-exam-engine'),
            'review'       => __('Review answers', 'turgor-exam-engine'),
            'reviewWithheld' => __('The answers are not shown for this quiz yet. Your score is above.', 'turgor-exam-engine'),
            'backToCourse' => __('Back to course', 'turgor-exam-engine'),
            'retake'       => __('Retake quiz', 'turgor-exam-engine'),
            /* translators: %s: the pass mark as a percentage, e.g. "60%" */
            'passMarkWas'  => __('Pass mark was %s', 'turgor-exam-engine'),
            'saving'       => __('Saving…', 'turgor-exam-engine'),
            'saved'        => __('Saved', 'turgor-exam-engine'),
            'saveFailed'   => __('Not saved - check your connection', 'turgor-exam-engine'),
            'unsaved'      => __('Some answers could not be saved yet. Check your connection - we are retrying. Your quiz has not been submitted.', 'turgor-exam-engine'),

            // Offered after a failed start, submit or review - never after a
            // stale nonce, which would fail identically for ever.
            'retry'        => __('Try again', 'turgor-exam-engine'),
            'clear'        => __('Clear answer', 'turgor-exam-engine'),
            'hint'         => __('Hint', 'turgor-exam-engine'),
            'timeLeft'     => __('Time left', 'turgor-exam-engine'),
            // Spoken to screen readers at two points of the countdown.
            'fiveLeft'     => __('5 minutes left', 'turgor-exam-engine'),
            'oneLeft'      => __('1 minute left', 'turgor-exam-engine'),

            // The intro screen, before an attempt exists - facts about the
            // quiz's shape, never its content. See bootData()'s own docblock.
            /* translators: %s: how many questions the quiz asks */
            'questions'    => __('%s questions', 'turgor-exam-engine'),
            'questionOne'  => __('1 question', 'turgor-exam-engine'),
            /* translators: %s: the time limit, already formatted as MM:SS */
            'timeLimit'    => __('Time limit: %s', 'turgor-exam-engine'),
            // A single %, not %% - format() below is a small custom
            // replacer, not PHP's sprintf(), and has no idea %% means a
            // literal percent sign. Written as %% here once, this rendered
            // as "Pass mark: 80%%" on every quiz intro screen.
            /* translators: %s: the percentage needed to pass */
            'passMark'     => __('Pass mark: %s%', 'turgor-exam-engine'),
            'timeUp'       => __('Time is up. Submitting your answers…', 'turgor-exam-engine'),
            'expired'      => __('Your time has run out. Submit to have what you answered marked.', 'turgor-exam-engine'),
            'passage'      => __('Reading passage', 'turgor-exam-engine'),
            /* translators: %1$s: the current question's number, %2$s: total questions in the paper */
            'questionOf'   => __('Question %1$s of %2$s', 'turgor-exam-engine'),
            /* translators: %1$s: how many questions are answered so far, %2$s: total questions in the paper */
            'answered'     => __('%1$s of %2$s answered', 'turgor-exam-engine'),
            /* translators: %s: marks for a question worth exactly one mark */
            'mark'         => __('%s mark', 'turgor-exam-engine'),
            /* translators: %s: how many marks the question is worth */
            'marks'        => __('%s marks', 'turgor-exam-engine'),
            /* translators: %s: the negative-marking penalty for a wrong answer */
            'penalty'      => __('%s for a wrong answer', 'turgor-exam-engine'),
            /* translators: %s: a percentage, e.g. "25%" */
            'penaltyShare' => __('Wrong answers lose %s of a question\'s marks', 'turgor-exam-engine'),
            'chooseOne'    => __('Choose one answer.', 'turgor-exam-engine'),
            'chooseMany'   => __('Choose all that apply.', 'turgor-exam-engine'),
            'fillGaps'     => __('Type your answer into each gap.', 'turgor-exam-engine'),
            'typeAnswer'   => __('Type your answer.', 'turgor-exam-engine'),
            'writeEssay'   => __('Write your answer. Your teacher will mark it.', 'turgor-exam-engine'),
            'putInOrder'   => __('Put these in the right order.', 'turgor-exam-engine'),
            'moveUp'       => __('Move up', 'turgor-exam-engine'),
            'moveDown'     => __('Move down', 'turgor-exam-engine'),
            'matchEach'    => __('Choose the match for each item.', 'turgor-exam-engine'),
            'chooseMatch'  => __('Choose…', 'turgor-exam-engine'),
            'rateIt'       => __('Choose one point on the scale.', 'turgor-exam-engine'),

            /* translators: %s: the gap's number within the sentence */
            'gapNumber'    => __('Gap %s', 'turgor-exam-engine'),

            // No "this question type is not supported" string, deliberately.
            // A paper carrying one is refused whole - see UNSUPPORTED - so the
            // client never meets one and a string for it would be a claim
            // about behaviour that does not exist.
            /* translators: %1$s: the score achieved, %2$s: the maximum possible score */
            'score'        => __('You scored %1$s out of %2$s', 'turgor-exam-engine'),
            'passed'       => __('Passed', 'turgor-exam-engine'),
            'failed'       => __('Not passed', 'turgor-exam-engine'),
            'correct'      => __('Correct', 'turgor-exam-engine'),
            'wrong'        => __('Wrong', 'turgor-exam-engine'),
            'blank'        => __('Not answered', 'turgor-exam-engine'),
            'awaiting'     => __('Waiting for marking', 'turgor-exam-engine'),
            'awaitingNoteOne' => __('One written answer will be marked by your teacher; your score will go up by whatever they award.', 'turgor-exam-engine'),
            /* translators: %s: how many written answers a teacher has still to mark (always more than one) */
            'awaitingNote' => __('%s written answers will be marked by your teacher; your score will go up by whatever they award.', 'turgor-exam-engine'),
            'yourOrder'    => __('Your order', 'turgor-exam-engine'),
            'correctOrder' => __('Correct order', 'turgor-exam-engine'),
            'yourAnswer'   => __('Your answer', 'turgor-exam-engine'),
            'theAnswer'    => __('Correct answer', 'turgor-exam-engine'),
            'explanation'  => __('Explanation', 'turgor-exam-engine'),
            'error'        => __('Something went wrong. Please reload the page.', 'turgor-exam-engine'),
            'stale'        => __('Your session has expired. Please reload the page.', 'turgor-exam-engine'),

            // Reporting a question, from the review and from nowhere else -
            // a student who has just been shown the answer key is the only
            // one in a position to say the key is wrong, and the only one
            // for whom a report button is not a distraction mid-paper.
            'report'          => __('Report a problem with this question', 'turgor-exam-engine'),
            'reportReason'    => __('What kind of problem?', 'turgor-exam-engine'),
            'reportComment'   => __('What is wrong?', 'turgor-exam-engine'),
            'reportHint'      => __('Tell us what you saw - which option, and what you expected instead.', 'turgor-exam-engine'),
            'reportSend'      => __('Send report', 'turgor-exam-engine'),
            'reportSending'   => __('Sending…', 'turgor-exam-engine'),
            'reportSent'      => __('Thank you - somebody will look at this question.', 'turgor-exam-engine'),
            'reportEmpty'     => __('Please say what is wrong before sending.', 'turgor-exam-engine'),

            // The server's own sentence is preferred where it sends one -
            // "you have already reported this" and "too many reports today"
            // are both far more use than a generic failure. This is the
            // fallback for a request that never reached it at all.
            'reportFailed'    => __('That could not be sent. Please try again.', 'turgor-exam-engine'),
        ];
    }
}
