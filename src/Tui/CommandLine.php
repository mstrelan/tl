<?php

namespace Larowlan\Tl\Tui;

/**
 * Commands that can be typed in the terminal UI.
 */
class CommandLine {

  /**
   * Arguments and descriptions, keyed by command.
   */
  const COMMANDS = [
    'start' => ['[ticket] [time spent] [comment]', 'Start a timer'],
    'add' => ['[ticket] [time spent] [comment]', 'Add time without starting a timer'],
    'stop' => ['', 'Stop the timer'],
    'comment' => ['[comment]', 'Comment on the highlighted entry'],
    'edit' => ['[time]', 'Change the time on the highlighted entry'],
    'delete' => ['', 'Delete the highlighted entry'],
    'alias' => ['[alias]', 'Give the highlighted ticket an alias'],
    'send' => ['', 'Check everything, then send'],
    'billable' => ['[day|week|fortnight|month|year]', 'See how much time is billable'],
    'help' => ['', 'List the keys'],
    'quit' => ['', 'Quit. The timer keeps running'],
  ];

  /**
   * Splits a line into a command and the rest.
   *
   * @return array{string, string|null}
   *   Command, and its arguments or NULL if there is no space after it yet.
   */
  public static function split(string $line): array {
    $parts = preg_split('/\s+/', ltrim($line), 2);
    return [strtolower($parts[0]), $parts[1] ?? NULL];
  }

  /**
   * Splits arguments into a ticket, time spent and comment.
   *
   * The time needs a unit, colon or decimal point, as otherwise it could be the
   * start of the comment.
   *
   * @return array{string, string, string}
   *   Ticket, time and comment. Any of them may be empty.
   */
  public static function splitEntry(string $arguments): array {
    $time = '\d+h\s*\d+m|\d+[hm]|\d+:[0-5]\d|\d*\.\d+';
    preg_match('/^(\S*)(?:\s+(' . $time . ')(?=\s|$))?(?:\s+(.*))?$/isu', trim($arguments), $matches);
    return [$matches[1] ?? '', $matches[2] ?? '', trim($matches[3] ?? '')];
  }

}
