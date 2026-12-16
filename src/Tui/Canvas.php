<?php

namespace Larowlan\Tl\Tui;

use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Display\Area;
use PhpTui\Tui\Extension\Core\Widget\BlockWidget;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Position\Position;
use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Title;
use PhpTui\Tui\Widget\Borders;
use PhpTui\Tui\Widget\BorderType;

/**
 * Draws text that always stays inside its bounds.
 */
class Canvas {

  /**
   * Constructs a new Canvas.
   */
  public function __construct(protected readonly BufferContext $context) {}

  /**
   * Gets the size of the canvas.
   */
  public function area(): Area {
    return $this->context->area;
  }

  /**
   * Writes text, shortening it to fit the width.
   *
   * @return int
   *   Number of columns used.
   */
  public function text(int $x, int $y, string $text, Style $style, int $width = PHP_INT_MAX): int {
    $area = $this->area();
    $width = min($width, $area->right() - $x);
    if ($width <= 0 || $x < $area->left() || $y < $area->top() || $y >= $area->bottom()) {
      return 0;
    }
    $text = static::fit($text, $width);
    $this->context->buffer->putString(Position::at($x, $y), $text, $style);
    return mb_strwidth($text);
  }

  /**
   * Restyles part of a row that has already been drawn.
   */
  public function restyle(int $x, int $y, int $width, Style $style): void {
    $area = $this->area();
    $width = min($width, $area->right() - $x);
    if ($width > 0 && $y >= $area->top() && $y < $area->bottom()) {
      $this->context->buffer->setStyle(Area::fromScalars($x, $y, $width, 1), $style);
    }
  }

  /**
   * Writes text that ends just before the given column.
   */
  public function textRight(int $x, int $y, string $text, Style $style): void {
    $this->text(max(0, $x - mb_strwidth($text)), $y, $text, $style);
  }

  /**
   * Writes a series of styled text.
   *
   * @param int $x
   *   Column.
   * @param int $y
   *   Row.
   * @param array<array{string, \PhpTui\Tui\Style\Style}> $parts
   *   Text and styles.
   * @param int $width
   *   Columns available.
   */
  public function parts(int $x, int $y, array $parts, int $width): void {
    foreach ($parts as [$text, $style]) {
      $used = $this->text($x, $y, $text, $style, $width);
      $x += $used;
      $width -= $used;
    }
  }

  /**
   * Draws an optional heading, and returns the space beneath it.
   *
   * The last row is left blank.
   */
  public function section(Area $area, string $title = '', string $detail = '', ?Style $muted = NULL): Area {
    $this->parts($area->left() + 2, $area->top(), [
      [$title, Style::default()->addModifier(Modifier::BOLD)],
      [$detail === '' ? '' : '  ' . $detail, $muted ?? Style::default()],
    ], $area->width - 4);
    return Area::fromScalars($area->left() + 2, $area->top() + 1, max(0, $area->width - 4), max(0, $area->height - 2));
  }

  /**
   * Draws a box with a title, and returns the space within it.
   */
  public function box(Area $area, string $title, Style $style): Area {
    $block = BlockWidget::default()
      ->borders(Borders::ALL)
      ->borderType(BorderType::Rounded)
      ->borderStyle($style);
    if ($title !== '') {
      $block->titles(Title::fromLine(Line::fromString(' ' . static::fit($title, max(0, $area->width - 6)) . ' ')))->titleStyle($style);
    }
    $this->context->draw($block, $area);
    $x = $area->left() + 2;
    return Area::fromScalars($x, $area->top() + 1, max(0, $area->width - 4), max(0, $area->height - 2));
  }

  /**
   * Opens a dialog over whatever has been drawn.
   */
  public function dialog(int $width, int $height, string $title, Style $style, Style $behind): Area {
    $screen = $this->area();
    $this->context->buffer->setStyle($screen, $behind->bg(AnsiColor::Reset)->removeModifier(Modifier::BOLD)->removeModifier(Modifier::REVERSED));
    $width = min($width, $screen->width - 2);
    $height = min($height, $screen->height - 2);
    $area = Area::fromScalars(intdiv($screen->width - $width, 2), intdiv($screen->height - $height, 2), $width, $height);
    $blank = Style::default()->fg(AnsiColor::Reset)->bg(AnsiColor::Reset);
    for ($y = $area->top(); $y < $area->bottom(); $y++) {
      // Double width characters would spill over the edge of the dialog.
      $edge = $this->context->buffer->get(Position::at($area->left() - 1, $y));
      if (mb_strwidth($edge->char) > 1) {
        $edge->setChar(' ');
      }
      $this->context->buffer->putString(Position::at($area->left(), $y), str_repeat(' ', $width), $blank);
    }
    return $this->box($area, $title, $style);
  }

  /**
   * Shortens text to a number of columns.
   */
  public static function fit(string $text, int $width): string {
    $text = preg_replace('/[\p{Cc}\p{Cf}\x{FE00}-\x{FE0F}]+/u', ' ', mb_scrub($text, 'UTF-8'));
    if ($width <= 0) {
      return '';
    }
    return mb_strwidth($text) <= $width ? $text : mb_strimwidth($text, 0, $width, '…', 'UTF-8');
  }

}
