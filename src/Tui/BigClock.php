<?php

namespace Larowlan\Tl\Tui;

/**
 * Renders a duration in digits three rows high.
 */
class BigClock {

  const GLYPHS = [
    '0' => ['███', '█ █', '█ █', '█ █', '███'],
    '1' => [' █ ', '██ ', ' █ ', ' █ ', '███'],
    '2' => ['███', '  █', '███', '█  ', '███'],
    '3' => ['███', '  █', '███', '  █', '███'],
    '4' => ['█ █', '█ █', '███', '  █', '  █'],
    '5' => ['███', '█  ', '███', '  █', '███'],
    '6' => ['███', '█  ', '███', '█ █', '███'],
    '7' => ['███', '  █', '  █', '  █', '  █'],
    '8' => ['███', '█ █', '███', '█ █', '███'],
    '9' => ['███', '█ █', '███', '  █', '███'],
    ':' => [' ', '█', ' ', '█', ' '],
  ];

  /**
   * Renders a duration as H:MM:SS.
   *
   * @return string[]
   *   Rows.
   */
  public static function rows(int $seconds): array {
    $text = sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60);
    $rows = [];
    // Terminal cells are about twice as tall as they are wide, so each one fits
    // two rows of a glyph.
    for ($row = 0; $row < 5; $row += 2) {
      $cells = [];
      foreach (str_split($text) as $char) {
        $upper = mb_str_split(static::GLYPHS[$char][$row]);
        $lower = mb_str_split(static::GLYPHS[$char][$row + 1] ?? '   ');
        $cells[] = implode('', array_map(fn (string $top, int $i) => match ([$top !== ' ', $lower[$i] !== ' ']) {
          [TRUE, TRUE] => '█',
          [TRUE, FALSE] => '▀',
          [FALSE, TRUE] => '▄',
          [FALSE, FALSE] => ' ',
        }, $upper, array_keys($upper)));
      }
      $rows[] = implode(' ', $cells);
    }
    return $rows;
  }

}
