<?php

namespace Larowlan\Tl\Tui;

use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Color\Color;
use PhpTui\Tui\Color\RgbColor;
use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Style\Style;

/**
 * Colours for the terminal UI.
 *
 * Other than for the highlighted row, the terminal's own text and background
 * colours are left alone, so that it works with both light and dark themes.
 */
class Theme {

  const COLORS = [
    'muted' => ['#7d8597', AnsiColor::DarkGray],
    'faint' => ['#565d6e', AnsiColor::DarkGray],
    'accent' => ['#9a90cf', AnsiColor::Magenta],
    'good' => ['#4fa984', AnsiColor::Green],
    'warn' => ['#c9964a', AnsiColor::Yellow],
    'bad' => ['#e5534b', AnsiColor::Red],
  ];

  /**
   * Colours used to tell tickets apart.
   */
  const TICKETS = [
    ['#6a9fc9', AnsiColor::Blue],
    ['#c08aa6', AnsiColor::LightMagenta],
    ['#6aaeab', AnsiColor::Cyan],
    ['#c79a6b', AnsiColor::LightYellow],
    ['#9a90cf', AnsiColor::Magenta],
    ['#93ad74', AnsiColor::LightGreen],
    ['#c4837c', AnsiColor::LightRed],
    ['#8296c4', AnsiColor::LightBlue],
  ];

  /**
   * Indexes into the ticket colours, keyed by ticket.
   *
   * @var int[]
   */
  protected array $assigned = [];

  /**
   * Constructs a new Theme.
   */
  public function __construct(protected readonly bool $trueColor) {}

  /**
   * Creates a theme to suit the terminal.
   */
  public static function detect(): self {
    return new self(in_array(getenv('COLORTERM'), ['truecolor', '24bit'], TRUE));
  }

  /**
   * Gets a style using a named colour.
   */
  public function style(string $name = 'text', bool $bold = FALSE): Style {
    return $this->build(static::COLORS[$name] ?? NULL, $bold);
  }

  /**
   * Gets the style for the highlighted row of a list.
   *
   * This sets both colours, so it is readable on light and dark backgrounds.
   */
  public function highlight(): Style {
    if ($this->trueColor) {
      return Style::default()->fg(RgbColor::fromHex('#ffffff'))->bg(RgbColor::fromHex('#4d4687'));
    }
    return Style::default()->fg(AnsiColor::Reset)->addModifier(Modifier::REVERSED);
  }

  /**
   * Gets the style for a ticket.
   */
  public function ticket(string $key): Style {
    $this->assigned[$key] ??= count($this->assigned) % count(static::TICKETS);
    return $this->build(static::TICKETS[$this->assigned[$key]], FALSE);
  }

  /**
   * Gets a style using the nth ticket colour.
   */
  public function nth(int $n): Style {
    return $this->build(static::TICKETS[$n % count(static::TICKETS)], FALSE);
  }

  /**
   * Builds a style.
   */
  protected function build(?array $color, bool $bold): Style {
    $style = Style::default()->fg($this->color($color));
    return $bold ? $style->addModifier(Modifier::BOLD) : $style;
  }

  /**
   * Picks the variation of a colour that the terminal supports.
   */
  protected function color(?array $color): Color {
    if (!$color) {
      return AnsiColor::Reset;
    }
    return $this->trueColor ? RgbColor::fromHex($color[0]) : $color[1];
  }

}
