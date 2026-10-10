<?php
declare(strict_types=1);

namespace Turgor\LMS\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

use Elementor\Widget_Base;
use Turgor\LMS\Render\Kses;

/**
 * The thin adapter between Elementor and a renderer of ours.
 *
 * ONE CLASS FOR EVERY WIDGET WE SUPPLY
 *
 * Elementor identifies a widget by the string get_name() returns, so a widget
 * per name would be a file per name differing in three lines. This takes the
 * name and the renderer as constructor arguments instead, which is legal
 * because Elementor is handed INSTANCES to register rather than class names.
 *
 * WHY THERE IS ALMOST NOTHING IN HERE
 *
 * This file cannot be loaded without Elementor - the parent class does not
 * otherwise exist - so nothing in it can be exercised by the test suite. That
 * is the entire reason the markup lives in Render\CourseContent behind a plain
 * static call: everything with a decision in it is over there and tested, and
 * what is left here is a name, a title and a delegation.
 *
 * PSR-4 autoloading is what makes this safe. The class is only resolved when
 * something names it, and the only thing that names it runs inside Elementor's
 * own registration hook - so on a site without Elementor this file is never
 * read and the missing parent never matters.
 *
 * ELEMENTOR ALSO CONSTRUCTS IT, WITH ITS OWN ARGUMENTS
 *
 * Registering an instance is only half of it. To render a saved widget,
 * Elements_Manager::create_element_instance() takes the registered instance's
 * get_class_name() and calls `new $class($elementData, $args)` - Widget_Base's
 * own signature. With a string first parameter that was a fatal TypeError on
 * every page carrying one of these widgets (/my-account/ has ld-profile).
 *
 * So the constructor accepts both shapes. Registration passes (name, renderer,
 * label) and records them against the name; Elementor passes the element data,
 * whose widgetType is that name, and the recorded renderer and label are
 * looked up from it.
 */
final class SuppliedWidget extends Widget_Base
{
    private string $widgetName;

    /** @var callable */
    private $renderer;

    private string $label;

    /**
     * Widget name => [renderer, label], as registered on this request.
     *
     * @var array<string, array{0: callable, 1: string}>
     */
    private static array $supplied = [];

    /**
     * @param string|array<string, mixed> $widgetName Our name when registering;
     *                                                Elementor's element data when it re-instantiates.
     * @param callable|mixed              $renderer   Our renderer; Elementor's $args when it re-instantiates.
     * @param array<string, mixed>        $data
     */
    public function __construct($widgetName = [], $renderer = null, string $label = '', array $data = [], $args = null)
    {
        if (is_array($widgetName)) {
            $data       = $widgetName;
            $args       = $renderer;
            $widgetName = (string) ($data['widgetType'] ?? '');

            [$renderer, $label] = self::$supplied[$widgetName] ?? [static fn (): string => '', $widgetName];
        } else {
            self::$supplied[$widgetName] = [$renderer, $label];
        }

        $this->widgetName = $widgetName;
        $this->renderer   = $renderer;
        $this->label      = $label;

        parent::__construct($data, $args);
    }

    public function get_name(): string
    {
        return $this->widgetName;
    }

    public function get_title(): string
    {
        return $this->label;
    }

    public function get_icon(): string
    {
        return 'eicon-bullet-list';
    }

    /**
     * @return string[]
     */
    public function get_categories(): array
    {
        return ['general'];
    }

    protected function render(): void
    {
        // The renderer escapes field by field; Kses::allowed() rather than
        // wp_kses_post() keeps the enrol/sign-in forms some widgets draw.
        echo wp_kses(($this->renderer)(get_the_ID()), Kses::allowed());
    }
}
