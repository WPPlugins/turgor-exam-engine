<?php
declare(strict_types=1);

namespace Turgor\LMS\Api;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Api\Handlers\CataloguePreview;
use Turgor\LMS\Api\Handlers\CompleteLesson;
use Turgor\LMS\Api\Handlers\Courses;
use Turgor\LMS\Api\Handlers\DashboardSummary;
use Turgor\LMS\Api\Handlers\Enrollment;
use Turgor\LMS\Api\Handlers\FreeEnroll;
use Turgor\LMS\Api\Handlers\LessonDetail;
use Turgor\LMS\Api\Handlers\Lessons;
use Turgor\LMS\Api\Handlers\Outline;
use Turgor\LMS\Api\Handlers\Passages;
use Turgor\LMS\Api\Handlers\QuestionMeta;
use Turgor\LMS\Api\Handlers\Questions;
use Turgor\LMS\Api\Handlers\QuizAttempts;
use Turgor\LMS\Api\Handlers\ResolveLink;
use Turgor\LMS\Api\Handlers\Quizzes;
use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Write\QuizAttempt;
use WP_REST_Request;

/**
 * The plugin's REST API, under its own namespace.
 *
 * Every route is served on every site, always: course and lesson lists, the
 * course outline, enrolment, completion, and sitting a quiz (start, paper,
 * answer, submit, review), which the website's own quiz player uses.
 *
 * definitions() is public so a site that has older clients calling other
 * addresses can serve the same handlers there itself - the Lesson Basket
 * app's API does that for its lb/v1 names. Nothing in this plugin knows
 * about those clients.
 */
final class Routes
{
    public const NAMESPACE = 'turgee/v1';

    /** The student dashboard's summary has its own namespace. */
    public const DASHBOARD_NAMESPACE = 'turgee-dashboard/v1';

    /**
     * @deprecated 0.3.8 Kept so an older Turgor Exam Engine Pro, which
     *             registers a route at this priority while the site loads,
     *             keeps working until it is updated. Not used here.
     */
    public const PRIORITY = 20;

    /**
     * @deprecated 0.3.8 The option the old per-route switch read. Nothing in
     *             this plugin reads it any more; kept for older add-ons that
     *             still name the constant.
     */
    public const OPTION = 'turgee_api_claimed_routes';

    public const LESSONS = 'lessons';
    public const QUIZZES = 'quizzes';
    public const LESSON_DETAIL = 'lesson_detail';
    public const COURSES = 'courses';
    public const DASHBOARD_SUMMARY = 'dashboard_summary';
    public const COMPLETE_LESSON = 'complete_lesson';
    public const ENROLLMENT = 'enrollment';
    public const ENROLLMENT_DETAIL = 'enrollment_detail';
    public const ENROLL_FREE_COURSE = 'enroll_free_course';

    /** The course as a tree (Handlers\Outline). */
    public const OUTLINE = 'outline';

    /**
     * Sitting a quiz: start -> paper -> answer -> submit -> review. Graded
     * here rather than by the client - see Handlers\QuizAttempts.
     */
    public const ATTEMPT_START = 'attempt_start';
    public const ATTEMPT_PAPER = 'attempt_paper';
    public const ATTEMPT_ANSWER = 'attempt_answer';
    public const ATTEMPT_SUBMIT = 'attempt_submit';
    public const ATTEMPT_REVIEW = 'attempt_review';

    /**
     * Maps a course or lesson URL on this site to the IDs the app navigates
     * by, so a tapped website link opens the app's own screen (Android App
     * Links).
     */
    public const RESOLVE_LINK = 'resolve_link';

    /**
     * The public course list a preview of the site as an app reads. Off until
     * the site owner turns it on in Settings.
     */
    public const CATALOGUE_PREVIEW = 'catalogue_preview';

    /** Question Studio (Admin\Studio). Every one needs turgee_manage_questions. */
    public const QUESTIONS = 'questions';
    public const QUESTION = 'question';
    public const QUESTION_META = 'question_meta';
    public const QUESTION_CREATE = 'question_create';
    public const QUESTION_UPDATE = 'question_update';
    public const QUESTION_DELETE = 'question_delete';
    public const QUESTION_VALIDATE = 'question_validate';
    public const QUESTION_DUPLICATE = 'question_duplicate';
    public const PASSAGES = 'passages';
    public const PASSAGE = 'passage';
    public const PASSAGE_CREATE = 'passage_create';
    public const PASSAGE_UPDATE = 'passage_update';

    public static function boot(): void
    {
        add_action('rest_api_init', [self::class, 'register']);
    }

    public static function register(): void
    {
        foreach (self::definitions() as $definition) {
            register_rest_route(
                $definition['namespace'] ?? self::NAMESPACE,
                $definition['route'],
                [
                    'methods'             => $definition['methods'],
                    'callback'            => $definition['callback'],
                    'permission_callback' => $definition['permission_callback'],
                    'args'                => $definition['args'] ?? [],
                ]
            );
        }
    }

    /**
     * Every route this plugin serves, keyed by a stable name.
     *
     * @return array<string, array{route:string, methods:string, callback:callable, permission_callback:callable, namespace?:string, args?:array<string,mixed>}>
     */
    public static function definitions(): array
    {
        return [
            self::DASHBOARD_SUMMARY => [
                'namespace' => self::DASHBOARD_NAMESPACE,
                'route'     => '/summary',
                'methods'   => 'GET',
                'callback'  => [DashboardSummary::class, 'handle'],

                // Matches class-lb-rest.php exactly. The payload is entirely
                // about the current user, so being logged in IS the check.
                'permission_callback' => static fn (): bool => is_user_logged_in(),
            ],

            self::COURSES => [
                'route'    => '/courses',
                'methods'  => 'GET',
                'callback' => [Courses::class, 'handle'],

                // Matches the legacy exactly. `enrolled` is a flag the app
                // renders a lock from, not a gate - the catalogue is meant to
                // show courses the student has not bought.
                'permission_callback' => static fn (): bool => is_user_logged_in(),
            ],

            self::OUTLINE => [
                'route'               => '/courses/(?P<course_id>\d+)/outline',
                'methods'             => 'GET',
                'callback'            => [Outline::class, 'handle'],
                // Titles and completion only, like /lessons: the app shows the
                // outline of a course before it is bought.
                'permission_callback' => static fn (): bool => is_user_logged_in(),
                'args'                => [
                    'course_id' => [
                        'required'          => true,
                        'sanitize_callback' => 'absint',
                        'validate_callback' => static fn ($value): bool => absint($value) > 0,
                    ],
                ],
            ],
            self::LESSONS => [
                'route'    => '/lessons',
                'methods'  => 'GET',
                'callback' => [Lessons::class, 'handle'],

                // The legacy callback is `function () { return true; }` - the
                // course syllabus of every paid course is readable by anyone
                // on the internet, logged in or not. Titles and structure
                // only, no lesson bodies, which is why it has never looked
                // like a leak.
                //
                // Requiring a login is the smallest change that is still an
                // improvement, and is what the sibling routes already do. It
                // is deliberately NOT a per-course access check: the app
                // fetches the syllabus to render the locked-course preview,
                // so gating on enrollment here would blank that screen.
                'permission_callback' => static fn (): bool => is_user_logged_in(),

                'args' => [
                    'course' => [
                        'required'          => true,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                        'validate_callback' => static fn ($value): bool => absint($value) > 0,
                    ],
                ],
            ],

            self::LESSON_DETAIL => [
                'route'    => '/lessons/(?P<lesson_id>\d+)',
                'methods'  => 'GET',
                'callback' => [LessonDetail::class, 'handle'],

                // THE POINT OF CLAIMING THIS ROUTE.
                //
                // The live callback is `is_user_logged_in()` and nothing more,
                // so any account can read any paid lesson's rendered body by
                // ID. The app never asks for a locked one, which is why it has
                // never looked wrong - but the endpoint does not require the
                // app.
                //
                // Unlike /lessons, this one IS a per-course check: the
                // syllabus is a preview and the body is the product.
                'permission_callback' => [self::class, 'canReadStep'],

                'args' => [
                    'lesson_id' => [
                        'required'          => true,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                        'validate_callback' => static fn ($value): bool => absint($value) > 0,
                    ],
                    // Passed to the turgee_lesson_app_source and
                    // turgee_lesson_app_detail filters; this plugin does
                    // nothing else with it. Never an error, so an app that
                    // always sends the reader's locale keeps working.
                    'lang' => [
                        'required' => false,
                        'type'     => 'string',
                    ],
                ],
            ],

            self::ENROLLMENT => [
                'route'    => '/enrollment',
                'methods'  => 'GET',
                'callback' => [Enrollment::class, 'handleList'],

                // The payload is entirely about the caller, so being logged in
                // IS the check. There is no legacy handler to match here -
                // this route has never existed.
                'permission_callback' => static fn (): bool => is_user_logged_in(),
            ],

            self::ENROLLMENT_DETAIL => [
                'route'    => '/enrollment/(?P<course_id>\d+)',
                'methods'  => 'GET',
                'callback' => [Enrollment::class, 'handleOne'],

                // Deliberately NOT a per-course access check: the answer to
                // "may I open this course" is the RESPONSE, not the gate.
                // Refusing here would make "locked" and "offline"
                // indistinguishable to the app, which falls back to its stale
                // cache on any error.
                'permission_callback' => static fn (): bool => is_user_logged_in(),

                'args' => [
                    'course_id' => [
                        'required'          => true,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                        'validate_callback' => static fn ($value): bool => absint($value) > 0,
                    ],
                ],
            ],

            self::ENROLL_FREE_COURSE => [
                'route'    => '/courses/(?P<course_id>\d+)/enroll',
                'methods'  => 'POST',
                'callback' => [FreeEnroll::class, 'course'],

                // Login is the whole check here - FreeEnrollment::course()
                // itself refuses anything that is not actually free, the
                // same repeated-check discipline UnlockCourse's own docblock
                // describes for a purchase.
                'permission_callback' => static fn (): bool => is_user_logged_in(),

                'args' => [
                    'course_id' => [
                        'required'          => true,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                        'validate_callback' => static fn ($value): bool => absint($value) > 0,
                    ],
                ],
            ],

            // ENROLL_FREE_PRODUCT (/products/{id}/enroll) moved to Turgor
            // LMS Pro along with Products - Pro registers this route
            // itself, directly, on its own rest_api_init.

            self::COMPLETE_LESSON => [
                'route'    => '/lessons/(?P<lesson_id>\d+)/complete',
                'methods'  => 'POST',
                'callback' => [CompleteLesson::class, 'handle'],

                // A per-course check, not merely a login. This one WRITES, so
                // the weaker check the read paths inherited would let any
                // account record progress against a course it does not own -
                // inflating a stranger's dashboard, and their completion state
                // with it.
                'permission_callback' => [self::class, 'canReadStep'],

                'args' => [
                    'lesson_id' => [
                        'required'          => true,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                        'validate_callback' => static fn ($value): bool => absint($value) > 0,
                    ],
                ],
            ],

            // UNLOCK_COURSE (/unlock-course, Google Play Billing) moved to
            // Turgor Exam Engine Pro along with Play Billing - Pro registers this
            // route itself, directly, on its own rest_api_init, with the
            // exact same permission check and args this used to carry
            // (Task 10's identity-spoofing fix - see UnlockCourse's own
            // docblock, now in Pro). See Part D of the Free/Pro split plan
            // for what a Free-only install without Pro means for this
            // route.

            self::QUIZZES => [
                'route'    => '/quizzes',
                'methods'  => 'GET',
                'callback' => [Quizzes::class, 'handle'],

                // Matches the legacy, which already requires a login here.
                // Not a per-course check for the same reason as /lessons:
                // the app lists a locked course's quizzes in its preview.
                'permission_callback' => static fn (): bool => is_user_logged_in(),

                'args' => [
                    'lesson' => [
                        'required'          => true,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                        'validate_callback' => static fn ($value): bool => absint($value) > 0,
                    ],
                ],
            ],

            self::ATTEMPT_START => [
                'route'    => '/quizzes/(?P<quiz_id>\d+)/attempts',
                'methods'  => 'POST',
                'callback' => [QuizAttempts::class, 'start'],

                // A per-course check. This WRITES, and it writes an attempt
                // that will end up on a dashboard and in a completion rule, so
                // the login-only check the catalogue routes inherited is not
                // enough here - it would let any account sit any paid quiz.
                'permission_callback' => [self::class, 'canSitQuiz'],

                'args' => [
                    'quiz_id' => [
                        'required'          => true,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                        'validate_callback' => static fn ($value): bool => absint($value) > 0,
                    ],
                ],
            ],

            self::ATTEMPT_PAPER => [
                'route'               => '/attempts/(?P<attempt_id>\d+)',
                'methods'             => 'GET',
                'callback'            => [QuizAttempts::class, 'paper'],
                'permission_callback' => [self::class, 'ownsAttempt'],
                'args'                => self::attemptArgs(),
            ],

            self::ATTEMPT_ANSWER => [
                'route'               => '/attempts/(?P<attempt_id>\d+)/answers',
                'methods'             => 'POST',
                'callback'            => [QuizAttempts::class, 'answer'],
                'permission_callback' => [self::class, 'ownsAttempt'],

                'args' => self::attemptArgs() + [
                    'question_id' => [
                        'required'          => true,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                        'validate_callback' => static fn ($value): bool => absint($value) > 0,
                    ],

                    // A LIST, and an empty one is meaningful: it is how a
                    // student clears a choice they no longer want, which under
                    // negative marking is the difference between a blank and a
                    // penalty. So it is not `required`, and no default is
                    // declared that would turn an absent key into a selection.
                    'selected' => [
                        'required' => false,
                        'type'     => 'array',
                        'items'    => ['type' => 'integer'],
                    ],

                    // Typed answers for a fill-in-the-blank question, one per
                    // gap, in order. A SEPARATE parameter rather than strings
                    // in `selected`, because which one a question uses is
                    // decided by its type and never by which array turned up -
                    // a client sending both must not get to choose how its
                    // answer is marked.
                    'filled' => [
                        'required' => false,
                        'type'     => 'array',
                        'items'    => ['type' => 'string'],
                    ],
                ],
            ],

            self::ATTEMPT_SUBMIT => [
                'route'               => '/attempts/(?P<attempt_id>\d+)/submit',
                'methods'             => 'POST',
                'callback'            => [QuizAttempts::class, 'submit'],
                'permission_callback' => [self::class, 'ownsAttempt'],
                'args'                => self::attemptArgs(),
            ],

            self::ATTEMPT_REVIEW => [
                'route'               => '/attempts/(?P<attempt_id>\d+)/review',
                'methods'             => 'GET',
                'callback'            => [QuizAttempts::class, 'review'],

                // The only response in the programme that carries the answer
                // key. Ownership is checked here and the graded-or-not check
                // is in the handler, so neither one is the only thing standing
                // between a student and the key.
                'permission_callback' => [self::class, 'ownsAttempt'],
                'args'                => self::attemptArgs(),
            ],

            self::RESOLVE_LINK => [
                'route'    => '/resolve-link',
                'methods'  => 'GET',
                'callback' => [ResolveLink::class, 'handle'],

                // No login. Only published courses and lessons resolve, so
                // the answer is what opening the URL in a browser shows - and
                // the app receives a link before it knows whether anyone is
                // signed in.
                'permission_callback' => '__return_true',

                'args' => [
                    'url' => [
                        'required'          => true,
                        'type'              => 'string',
                        'sanitize_callback' => 'esc_url_raw',
                        'validate_callback' => static fn ($value): bool => is_string($value) && $value !== '',
                    ],
                ],
            ],

            self::CATALOGUE_PREVIEW => [
                'route'    => '/catalogue-preview',
                'methods'  => 'GET',
                'callback' => [CataloguePreview::class, 'handle'],

                // No login, by design: a preview is built before anyone has
                // an account. The handler refuses while the owner's setting
                // is off, and serves only what the course pages already show.
                'permission_callback' => '__return_true',
            ],

            self::QUESTIONS => [
                'route'               => '/questions',
                'methods'             => 'GET',
                'callback'            => [Questions::class, 'index'],
                'permission_callback' => [Questions::class, 'canManage'],
            ],

            self::QUESTION => [
                'route'               => '/questions/(?P<question_id>\d+)',
                'methods'             => 'GET',
                'callback'            => [Questions::class, 'show'],
                'permission_callback' => [Questions::class, 'canManage'],
                'args'                => self::questionIdArg(),
            ],

            self::QUESTION_META => [
                'route'               => '/question-meta',
                'methods'             => 'GET',
                'callback'            => [QuestionMeta::class, 'handle'],
                'permission_callback' => [Questions::class, 'canManage'],
            ],

            self::QUESTION_CREATE => [
                'route'               => '/questions',
                'methods'             => 'POST',
                'callback'            => [Questions::class, 'store'],
                'permission_callback' => [Questions::class, 'canManage'],
            ],

            // Checks a question without saving it. Registered as its own path,
            // not a question id, so (?P<question_id>\d+) can never match it.
            self::QUESTION_VALIDATE => [
                'route'               => '/questions/validate',
                'methods'             => 'POST',
                'callback'            => [Questions::class, 'validate'],
                'permission_callback' => [Questions::class, 'canManage'],
            ],

            self::QUESTION_UPDATE => [
                'route'               => '/questions/(?P<question_id>\d+)',
                'methods'             => 'PUT',
                'callback'            => [Questions::class, 'update'],
                'permission_callback' => [Questions::class, 'canChange'],
                'args'                => self::questionIdArg(),
            ],

            self::QUESTION_DELETE => [
                'route'               => '/questions/(?P<question_id>\d+)',
                'methods'             => 'DELETE',
                'callback'            => [Questions::class, 'destroy'],
                'permission_callback' => [Questions::class, 'canChange'],
                'args'                => self::questionIdArg(),
            ],

            self::QUESTION_DUPLICATE => [
                'route'               => '/questions/(?P<question_id>\d+)/duplicate',
                'methods'             => 'POST',
                'callback'            => [Questions::class, 'duplicate'],
                'permission_callback' => [Questions::class, 'canChange'],
                'args'                => self::questionIdArg(),
            ],
            self::PASSAGES => [
                'route'               => '/passages',
                'methods'             => 'GET',
                'callback'            => [Passages::class, 'index'],
                'permission_callback' => [Questions::class, 'canManage'],
            ],
            self::PASSAGE => [
                'route'               => '/passages/(?P<passage_id>\d+)',
                'methods'             => 'GET',
                'callback'            => [Passages::class, 'show'],
                'permission_callback' => [Questions::class, 'canManage'],
                'args'                => self::passageIdArg(),
            ],
            self::PASSAGE_CREATE => [
                'route'               => '/passages',
                'methods'             => 'POST',
                'callback'            => [Passages::class, 'store'],
                'permission_callback' => [Questions::class, 'canManage'],
            ],
            self::PASSAGE_UPDATE => [
                'route'               => '/passages/(?P<passage_id>\d+)',
                'methods'             => 'PUT',
                'callback'            => [Passages::class, 'update'],
                'permission_callback' => [Passages::class, 'canChange'],
                'args'                => self::passageIdArg(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function attemptArgs(): array
    {
        return [
            'attempt_id' => [
                'required'          => true,
                'type'              => 'integer',
                'sanitize_callback' => 'absint',
                'validate_callback' => static fn ($value): bool => absint($value) > 0,
            ],
        ];
    }

    /**
     * May this caller read this step's body?
     *
     * The callback that closes S1: the live GET /lessons/{id} checks only
     * is_user_logged_in(), so any account can read any paid lesson by ID.
     *
     * It refuses a step belonging to no course, which is a deliberate
     * tightening. Draft-course lessons and the 91 lessons that sit in no
     * imported course become unreadable to ordinary users - none are reachable
     * from the app, which lists steps from the course builder, and content
     * outside any course should not be readable simply because nothing claims
     * it. Staff keep access so work in progress can still be opened.
     */
    public static function canReadStep(WP_REST_Request $request): bool
    {
        $stepId = (int) $request['lesson_id'];

        return self::isVisible($stepId, true)
            && CourseAccess::userCanReadStep(get_current_user_id(), $stepId);
    }

    /**
     * Is this post one the caller could open on the website at all?
     *
     * COURSE ACCESS IS NOT THE WHOLE QUESTION. CourseAccess answers "may this
     * student open this course's steps" from the course structure, which
     * lists a step whatever its post status. On the website WordPress itself
     * refuses a draft, a scheduled or a private post before any of this
     * plugin's code runs; over REST nothing did, so a lesson still being
     * written was readable by id by anyone with access to its course - and
     * for an open course that is anyone at all.
     *
     * So: published, or the caller is somebody WordPress would show it to
     * anyway (`read_post` covers private posts for those who may read them,
     * and drafts for those who may edit them).
     *
     * A password-protected lesson is refused where its BODY is what is
     * returned ($body). The website asks for the password first; this route
     * has no way to, and a caller who can edit the post never needed one.
     *
     * An id with no post behind it is left to the checks that follow, which
     * already refuse it.
     */
    private static function isVisible(int $postId, bool $body = false): bool
    {
        $post = get_post($postId);

        if (! $post instanceof \WP_Post) {
            return true;
        }

        // WordPress cannot answer a capability question about a post whose
        // type is not registered (it reports the call as a mistake), so such
        // a post is simply not one of the exceptions below.
        $known = post_type_exists($post->post_type);

        if ($post->post_status !== 'publish' && ! ($known && current_user_can('read_post', $postId))) {
            return false;
        }

        if ($body && (string) $post->post_password !== '' && ! ($known && current_user_can('edit_post', $postId))) {
            return false;
        }

        return true;
    }

    /**
     * May this caller sit this quiz?
     *
     * The quiz POST id is a step in turgee_lesson_structure, so the same access
     * question that guards a lesson body answers this one - courseIdForStep()
     * already makes the second hop from a child step up to its lesson.
     */
    public static function canSitQuiz(WP_REST_Request $request): bool
    {
        $quizPostId = (int) $request['quiz_id'];

        // A quiz still in draft is not sat by students, however open its
        // course is - see isVisible().
        return self::isVisible($quizPostId)
            && CourseAccess::userCanReadStep(get_current_user_id(), $quizPostId);
    }

    /**
     * Does this attempt belong to the caller?
     *
     * THE CHECK THE WHOLE FEATURE RESTS ON
     *
     * Attempt IDs are sequential integers in a single table shared by every
     * student on the site. Without this, subtracting one from your own attempt
     * ID reads somebody else's paper, and POSTing to it answers on their behalf
     * - and after they submit, /review hands over the marked script.
     *
     * Ownership is read from the attempt row rather than passed in, because a
     * user ID supplied by the caller is not evidence of anything.
     *
     * Logged out is refused before the lookup: get_current_user_id() returns 0
     * for an anonymous request, and an attempt row can never have user_id 0, so
     * the comparison would already fail - but relying on that is relying on a
     * coincidence of two unrelated conventions, and it costs one line to not.
     */
    public static function ownsAttempt(WP_REST_Request $request): bool
    {
        $userId = get_current_user_id();

        if ($userId <= 0) {
            return false;
        }

        return QuizAttempt::ownerOf((int) $request['attempt_id']) === $userId;
    }

    /** @return array<string, array<string, mixed>> */
    private static function questionIdArg(): array
    {
        return [
            'question_id' => [
                'required'          => true,
                'sanitize_callback' => 'absint',
                'validate_callback' => static fn ($value): bool => absint($value) > 0,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function passageIdArg(): array
    {
        return [
            'passage_id' => [
                'required'          => true,
                'sanitize_callback' => 'absint',
                'validate_callback' => static fn ($value): bool => absint($value) > 0,
            ],
        ];
    }
}
