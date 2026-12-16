<?php

namespace Larowlan\Tl\Tui;

use PhpTui\Tui\Display\Area;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Widget\Widget;

/**
 * Draws the terminal UI.
 */
class Screen {

  const MIN_WIDTH = 50;

  const MIN_HEIGHT = 15;

  /**
   * Constructs a new Screen.
   */
  public function __construct(protected readonly Theme $theme) {}

  /**
   * Gets a widget that draws the app.
   */
  public function render(App $app): Widget {
    return BufferWidget::new(function (BufferContext $context) use ($app): void {
      $canvas = new Canvas($context);
      $area = $canvas->area();
      if ($area->width < static::MIN_WIDTH || $area->height < static::MIN_HEIGHT) {
        $canvas->text(0, 0, sprintf('Window too small (min %d×%d)', static::MIN_WIDTH, static::MIN_HEIGHT), $this->theme->style('warn'));
        return;
      }
      if ($app->mode === Mode::Report) {
        $this->report($canvas, $app);
        return;
      }
      $this->home($canvas, $app);
      match ($app->mode) {
        Mode::Home, Mode::Report => NULL,
        Mode::Start => $this->start($canvas, $app),
        Mode::Command => $this->command($canvas, $app),
        Mode::Comment => $this->comment($canvas, $app),
        Mode::Edit => $this->edit($canvas, $app),
        Mode::Delete => $this->delete($canvas, $app),
        Mode::Alias => $this->alias($canvas, $app),
        Mode::Review => $this->review($canvas, $app),
        Mode::Sending => $this->sending($canvas, $app),
        Mode::Result => $this->result($canvas, $app),
        Mode::Help => $this->help($canvas),
      };
    });
  }

  /**
   * Draws the main screen.
   */
  protected function home(Canvas $canvas, App $app): void {
    $area = $canvas->area();
    $width = $area->width;
    $this->header($canvas);

    $y = 1;
    $tall = $area->height >= 24;
    $height = 5;
    $this->timer($canvas, $app, Area::fromScalars(0, $y, $width, $height));
    $y += $height;
    if ($tall) {
      $this->day($canvas, $app, Area::fromScalars(0, $y, $width, 4));
      $y += 4;
    }
    $this->entries($canvas, $app, Area::fromScalars(0, $y, $width, $area->height - $y - 1));
    $this->footer($canvas, $app, $area->height - 1);
  }

  /**
   * Draws the top line.
   */
  protected function header(Canvas $canvas): void {
    $width = $canvas->area()->width;
    $canvas->parts(1, 0, [
      ['tl', $this->theme->style('accent', TRUE)],
      ['  ' . date('l j F'), $this->theme->style('muted')],
    ], $width - 10);
    $canvas->textRight($width - 1, 0, date('g:ia'), $this->theme->style('muted'));
  }

  /**
   * Draws the billable report.
   */
  protected function report(Canvas $canvas, App $app): void {
    $report = $app->report;
    $screen = $canvas->area();
    $muted = $this->theme->style('muted');
    $this->header($canvas);

    $last = (clone $report->end)->modify('-1 second');
    $dates = $report->start->format('j M Y');
    if ($report->period !== 'day') {
      $dates = $report->start->format($report->start->format('Y') === $last->format('Y') ? 'j M' : 'j M Y') . ' to ' . $last->format('j M Y');
    }
    $inner = $canvas->section(Area::fromScalars(0, 2, $screen->width, 7), Report::PERIODS[$report->period], $dates, $muted);
    if (!$report->isLoaded()) {
      $canvas->textRight($inner->right(), 2, sprintf('Looking up tickets, %d of %d', $report->done(), $report->total), $this->theme->style('accent'));
    }
    $total = $report->seconds();
    $share = $total ? $report->billable / $total : 0;
    $rows = [
      ['Billable', $report->billable, $total && $share >= $report->target ? 'good' : 'warn'],
      ['Non-billable', $report->nonBillable, 'muted'],
    ];
    if ($report->unknown) {
      $rows[] = ['Unknown', $report->unknown, 'muted'];
    }
    $y = $inner->top();
    foreach ($rows as [$label, $seconds, $color]) {
      $this->reportRow($canvas, $inner, $y++, $label, $seconds, $total, $this->theme->style($color));
    }
    $canvas->text($inner->left(), $y, 'Total', $this->theme->style('text', TRUE));
    $canvas->textRight($inner->right() - 8, $y++, App::duration($total), $this->theme->style('text', TRUE));
    $note = sprintf('Aiming for %s%% billable.', round($report->target * 100, 1));
    if ($report->unknownTickets) {
      $note .= ' Unknown tickets were deleted or you have no access: ' . implode(', ', $report->unknownTickets);
    }
    $canvas->text($inner->left(), $y, $note, $muted, $inner->width);

    $projects = $report->projects();
    $area = Area::fromScalars(0, 9, $screen->width, $screen->height - 10);
    $inner = $canvas->section($area, 'Projects');
    if (!$projects && $report->isLoaded()) {
      $canvas->text($inner->left(), $inner->top(), 'No time was tracked.', $muted, $inner->width);
    }
    $offset = max(0, min($app->cursor, count($projects) - $inner->height));
    foreach (array_slice($projects, $offset, $inner->height) as $i => $project) {
      $style = $this->theme->style($project['billable'] ? 'accent' : 'muted');
      $this->reportRow($canvas, $inner, $inner->top() + $i, $project['name'], $project['seconds'], $total, $style);
    }
    $this->more($canvas, $area, $offset, count($projects), $inner->height);

    $keys = ['←' => 'earlier'];
    if ($report->next()) {
      $keys['→'] = 'later';
    }
    $keys += [
      'd' => 'day',
      'w' => 'week',
      'f' => 'fortnight',
      'm' => 'month',
      'y' => 'year',
      'tab' => 'next period',
      'esc' => 'back',
    ];
    $this->keys($canvas, 1, $screen->height - 1, $keys, $screen->width - 2);
  }

  /**
   * Draws a label, a bar, a duration and a percentage.
   */
  protected function reportRow(Canvas $canvas, Area $area, int $y, string $label, int $seconds, int $total, Style $style): void {
    $share = $total ? $seconds / $total : 0;
    $label_width = min(32, intdiv($area->width, 3));
    $bar_width = $area->width - $label_width - 20;
    $canvas->text($area->left(), $y, $label, $this->theme->style(), $label_width - 2);
    $length = $seconds ? max(1, (int) round($share * $bar_width)) : 0;
    $canvas->text($area->left() + $label_width, $y, str_repeat('▄', $length), $style);
    $canvas->textRight($area->right() - 8, $y, App::duration($seconds), $this->theme->style());
    $canvas->textRight($area->right(), $y, sprintf('%.1f%%', $share * 100), $style);
  }

  /**
   * Draws the running timer.
   */
  protected function timer(Canvas $canvas, App $app, Area $area): void {
    $entry = $app->sheet->running();
    $style = $this->theme->style($entry ? 'good' : 'faint');
    $inner = $canvas->section($area);
    $x = $inner->left();
    $y = $inner->top();
    $width = $inner->width;
    $seconds = $entry ? $entry->seconds() : 0;
    if ($width >= 70) {
      $rows = BigClock::rows($seconds);
      foreach ($rows as $i => $row) {
        $canvas->text($x, $y + $i, $row, $style);
      }
      $used = mb_strwidth($rows[0]) + 3;
      $x += $used;
      $width -= $used;
    }
    elseif ($entry) {
      $canvas->textRight($inner->right(), $y, gmdate('H:i:s', $seconds), $this->theme->style('good', TRUE));
    }

    if (!$entry) {
      $selected = $app->selectedEntry();
      $canvas->text($x, $y, 'No timer running', $this->theme->style('text', TRUE), $width);
      $canvas->parts($x, $y + 1, [
        ['n', $this->theme->style()],
        [' starts a ticket', $this->theme->style('muted')],
      ], $width);
      if ($selected) {
        $canvas->parts($x, $y + 2, [
          ['enter', $this->theme->style()],
          [' continues ', $this->theme->style('muted')],
          [$selected->key, $this->theme->ticket($selected->key)],
        ], $width);
      }
      return;
    }

    $start = $entry->slot->lastChunk()->getStart();
    $canvas->parts($x, $y, [
      [$entry->key, $this->theme->ticket($entry->key)],
      [$entry->aliases ? '  ' . implode(' ', $entry->aliases) : '', $this->theme->style('accent')],
      ['  since ' . date('g:ia', $start), $this->theme->style('muted')],
    ], $width - 9);
    $canvas->text($x, $y + 1, $entry->title, $this->theme->style('text', TRUE), $width);
    $y += 2;
    if ($entry->needsComment()) {
      $canvas->parts($x, $y, [
        ['No comment yet, press e to add one', $this->theme->style('warn')],
      ], $width);
    }
    else {
      $canvas->text($x, $y, $entry->comment(), $this->theme->style('muted'), $width);
    }
  }

  /**
   * Draws how the day has gone so far.
   */
  protected function day(Canvas $canvas, App $app, Area $area): void {
    $seconds = $app->sheet->roundedSecondsToday();
    $target = $app->sheet->targetSeconds();
    $inner = $canvas->section($area, 'Today', sprintf('%s of %s', App::duration($seconds), App::duration($target)), $this->theme->style('muted'));
    $width = $inner->width;
    $y = $inner->top();

    // What was worked on when, from 8am to 6pm or wider if need be.
    $midnight = TimeSheet::midnight();
    $from = mktime(8, 0, 0);
    $to = max(mktime(18, 0, 0), time());
    $spans = [];
    foreach ($app->sheet->entries() as $entry) {
      foreach ($entry->spansSince($midnight) as [$start, $end]) {
        $spans[] = [$start, $end, $entry->key];
        $from = min($from, $start);
        $to = max($to, $end);
      }
    }
    $from = $midnight + intdiv($from - $midnight, 3600) * 3600;
    $to = $midnight + (int) ceil(($to - $midnight) / 3600) * 3600;
    $column = fn (int $time): int => (int) floor(($time - $from) / ($to - $from) * $width);
    $canvas->text($inner->left(), $y, str_repeat('─', $width), $this->theme->style('faint'));
    foreach ($spans as [$start, $end, $key]) {
      $x = min($width - 1, $column($start));
      $length = max(1, min($width, $column($end)) - $x);
      $canvas->text($inner->left() + $x, $y, str_repeat('▄', $length), $this->theme->ticket($key));
    }

    $hours = ($to - $from) / 3600;
    $step = max(1, (int) ceil($hours * 6 / $width));
    for ($hour = 0; $hour < $hours; $hour += $step) {
      $time = $from + $hour * 3600;
      $canvas->text($inner->left() + $column($time), $y + 1, date('ga', $time), $this->theme->style('muted'), $inner->right() - $inner->left() - $column($time));
    }
    $now = min($width - 1, $column(time()));
    $canvas->text($inner->left() + $now, $y + 1, '▲', $this->theme->style('text', TRUE));
  }

  /**
   * Draws the list of entries.
   */
  protected function entries(Canvas $canvas, App $app, Area $area): void {
    $entries = array_values($app->sheet->entries());
    $unsent = $app->sheet->unsent();
    $rounded = array_sum(array_map(fn (Entry $entry) => $entry->roundedSeconds(), $unsent));
    $detail = $unsent ? sprintf('%s to send', App::duration($rounded)) : '';
    $inner = $canvas->section($area, 'Entries', $detail, $this->theme->style('muted'));
    if (!$entries) {
      $canvas->parts($inner->left(), $inner->top(), [
        ['Nothing here yet. Press ', $this->theme->style('muted')],
        ['n', $this->theme->style()],
        [' to start your first timer.', $this->theme->style('muted')],
      ], $inner->width);
      return;
    }
    $ids = [...array_map(fn (Entry $entry) => $entry->id(), $entries), App::NEW_ROW];
    $index = (int) array_search($app->selected, $ids, TRUE);
    $offset = static::offset($index, count($ids), $inner->height);
    // Only make room for dates if there is something from an earlier day.
    $dated = (bool) array_filter($entries, fn (Entry $entry) => !$entry->startedSince(TimeSheet::midnight()));
    foreach (array_slice($entries, $offset, $inner->height) as $i => $entry) {
      $this->entryRow($canvas, $entry, $inner, $inner->top() + $i, $entry->id() === $app->selected, $dated);
    }
    $y = $inner->top() + count($entries) - $offset;
    if ($y < $inner->bottom()) {
      $selected = $app->selected === App::NEW_ROW;
      $canvas->text($inner->left(), $y, '+ New timer', $this->theme->style($selected ? 'text' : 'muted', $selected), $inner->width);
      $this->mark($canvas, $inner->left() - 1, $y, $inner->width + 2, $selected);
    }
    $this->more($canvas, $area, $offset, count($entries), $inner->height);
  }

  /**
   * Draws one entry.
   */
  protected function entryRow(Canvas $canvas, Entry $entry, Area $area, int $y, bool $selected, bool $dated): void {
    $x = $area->left();
    $right = $area->right();
    $muted = $this->theme->style('muted');
    if ($entry->isRunning()) {
      $canvas->text($x, $y, '●', $this->theme->style('good', TRUE));
    }

    [$status, $color] = match (TRUE) {
      $entry->isRunning() => ['running', 'good'],
      $entry->isSent() => [$entry->isTooShort() ? 'skipped' : '✓ sent', 'muted'],
      $entry->isTooShort() => ['too short', 'muted'],
      $entry->needsComment() => ['comment?', 'warn'],
      default => ['ready', 'muted'],
    };
    $canvas->text($right - 9, $y, $status, $this->theme->style($color));
    // The exact time, then what it is rounded to.
    $canvas->textRight($right - 19, $y, App::duration($entry->seconds()) . ' →', $muted);
    $canvas->textRight($right - 11, $y, App::duration($entry->roundedSeconds()), $this->theme->style('text', $selected));
    if (!$entry->startedSince(TimeSheet::midnight())) {
      $canvas->textRight($right - 29, $y, date('D j', $entry->slot->getStart()), $this->theme->style('warn'));
    }

    $width = $area->width - ($dated ? 38 : 30);
    $key_width = min(12, max(8, intdiv($width, 3)));
    $canvas->text($x + 2, $y, $entry->key, $entry->isSent() ? $muted : $this->theme->ticket($entry->key), $key_width - 1);
    $x += 2 + $key_width;
    $width -= 1 + $key_width;
    $comment_width = $width >= 50 && $entry->comment() !== '' ? intdiv($width, 2) : 0;
    $aliases = $entry->aliases ? implode(' ', $entry->aliases) . '  ' : '';
    $title_style = match (TRUE) {
      $entry->isRunning() => $this->theme->style('good', TRUE),
      $entry->isSent() => $muted,
      default => $this->theme->style('text', $selected),
    };
    $canvas->parts($x, $y, [
      [$aliases, $entry->isSent() ? $muted : $this->theme->style('accent')],
      [$entry->title, $title_style],
    ], max(0, $width - $comment_width - 2));
    if ($comment_width) {
      $canvas->text($x + $width - $comment_width, $y, $entry->comment(), $muted, $comment_width - 1);
    }
    $this->mark($canvas, $area->left() - 1, $y, $area->width + 2, $selected);
  }

  /**
   * Marks a row of a list that has already been drawn, if it is highlighted.
   */
  protected function mark(Canvas $canvas, int $x, int $y, int $width, bool $selected): void {
    if ($selected) {
      $canvas->text($x, $y, '▌', $this->theme->style('accent', TRUE));
      $canvas->restyle($x, $y, $width, $this->theme->highlight());
    }
  }

  /**
   * Draws the available keys, with any message on the blank row above.
   */
  protected function footer(Canvas $canvas, App $app, int $y): void {
    $width = $canvas->area()->width - 2;
    if ($app->mode === Mode::Home && $app->message !== '') {
      // Replace the number of rows out of view if there isn't space for both.
      $message = mb_strwidth($app->message) > $width - 16 ? mb_str_pad($app->message, $width) : $app->message;
      $canvas->text(1, $y - 1, $message, $this->theme->style($app->isError ? 'bad' : 'good', TRUE), $width);
    }
    $running = $app->sheet->running();
    $keys = [
      'a' => 'add',
      'n' => 'new',
      'enter' => match (TRUE) {
        $app->selected === App::NEW_ROW => 'new timer',
        !$running => 'resume',
        $running->id() === $app->selected => 'stop',
        default => 'switch',
      },
      's' => 'stop',
      'e' => 'edit',
      'd' => 'delete',
      'ctrl+s' => 'send',
      'b' => 'billable',
      ':' => 'command',
      '?' => 'help',
      'q' => 'quit',
    ];
    if (!$running) {
      unset($keys['s']);
    }
    // Leave out what doesn't fit. Every key is listed in the help.
    foreach (['b', ':', 'd', 'e'] as $key) {
      if ($this->keysWidth($keys) > $width) {
        unset($keys[$key]);
      }
    }
    // Keys for the app itself go on the right, away from those for entries.
    $right = array_intersect_key($keys, [':' => TRUE, '?' => TRUE, 'q' => TRUE]);
    $left = array_diff_key($keys, $right);
    $this->keys($canvas, 1, $y, $left, $width);
    $offset = max($this->keysWidth($left) + 2, $width - $this->keysWidth($right));
    $this->keys($canvas, 1 + $offset, $y, $right, $width - $offset);
  }

  /**
   * Gets the number of columns a list of keys takes up.
   */
  protected function keysWidth(array $keys): int {
    $width = 0;
    foreach ($keys as $key => $label) {
      $width += mb_strwidth($key . $label) + 3;
    }
    return max(0, $width - 2);
  }

  /**
   * Draws a list of keys and what they do.
   */
  protected function keys(Canvas $canvas, int $x, int $y, array $keys, int $width): void {
    $parts = [];
    foreach ($keys as $key => $label) {
      $gap = $key === array_key_last($keys) ? '' : '  ';
      $parts[] = [(string) $key, $this->theme->style()];
      $parts[] = [' ' . $label . $gap, $this->theme->style('muted')];
    }
    $canvas->parts($x, $y, $parts, $width);
  }

  /**
   * Draws a dialog's keys, with any message on the blank row above.
   */
  protected function hint(Canvas $canvas, App $app, Area $area, array $keys): void {
    $y = $area->bottom() - 1;
    if ($app->busy !== '') {
      $canvas->text($area->left(), $y - 1, $app->busy, $this->theme->style('accent', TRUE), $area->width);
    }
    elseif ($app->message !== '' && $app->isError) {
      $canvas->text($area->left(), $y - 1, $app->message, $this->theme->style('bad', TRUE), $area->width);
    }
    $this->keys($canvas, $area->left(), $y, $keys, $area->width);
  }

  /**
   * Draws a text field.
   */
  protected function field(Canvas $canvas, TextInput $input, int $x, int $y, int $width, bool $focused = TRUE): void {
    $canvas->text($x, $y, '❯ ', $this->theme->style($focused ? 'accent' : 'faint', $focused));
    $x += 2;
    $width -= 2;
    $cursor = $focused ? Style::default()->addModifier(Modifier::REVERSED) : Style::default();
    if ($input->value === '') {
      $placeholder = $input->placeholder ?: ' ';
      $canvas->text($x, $y, $placeholder, $this->theme->style('muted'), $width);
      $canvas->text($x, $y, mb_substr($placeholder, 0, 1), $cursor);
      return;
    }
    // Keep the cursor in view.
    $before = mb_substr($input->value, 0, $input->cursor);
    while (mb_strwidth($before) > $width - 2) {
      $before = mb_substr($before, 1);
    }
    $after = mb_substr($input->value, $input->cursor) . ' ';
    $x += $canvas->text($x, $y, $before, $this->theme->style());
    $canvas->text($x, $y, $after, $this->theme->style(), $width - mb_strwidth($before));
    $canvas->text($x, $y, mb_substr($after, 0, 1), $cursor);
  }

  /**
   * Draws the ticket chooser.
   */
  protected function start(Canvas $canvas, App $app): void {
    $area = $this->dialog($canvas, 90, 22, $app->adding ? 'Add time' : 'Start a timer');
    $x = $area->left();
    $fields = $app->startFields();
    foreach (['Ticket', 'Comment', 'Time spent'] as $i => $label) {
      $focused = $i === $app->startField;
      $canvas->text($x, $area->top() + $i, $label, $this->theme->style($focused ? 'text' : 'muted', $focused));
      $this->field($canvas, $fields[$i], $x + 12, $area->top() + $i, $area->width - 12, $focused);
    }

    $rows = $app->rows();
    $top = $area->top() + 4;
    $height = $area->height - 6;
    if (!$rows) {
      $canvas->text($x, $top, 'No matches. Enter a ticket number or key to look it up.', $this->theme->style('muted'), $area->width);
    }
    $offset = static::offset($app->cursor, count($rows), $height);
    foreach (array_slice($rows, $offset, $height) as $i => $row) {
      $y = $top + $i;
      $selected = $offset + $i === $app->cursor;
      if (is_string($row)) {
        $canvas->text($x + 2, $y, sprintf('Look up %s', strtoupper($row)), $this->theme->style('text', $selected), $area->width - 2);
        $this->mark($canvas, $x, $y, $area->width, $selected);
        continue;
      }
      [$key, $title] = $app->describe($row);
      $note = $row->aliases ? implode(' ', $row->aliases) : $row->status;
      $note_width = min(24, mb_strwidth($note));
      $canvas->text($x + 2, $y, $key, $this->theme->ticket($key), 11);
      $canvas->text($x + 14, $y, $title, $this->theme->style('text', $selected), $area->width - 16 - $note_width);
      $canvas->textRight($area->right(), $y, Canvas::fit($note, $note_width), $this->theme->style($row->aliases ? 'accent' : 'muted'));
      $this->mark($canvas, $x, $y, $area->width, $selected);
    }
    $keys = ['enter' => $app->adding ? 'add' : 'start', '↑↓' => 'choose', 'tab' => 'next field'];
    if (!$app->hasAssigned) {
      $keys['ctrl+t'] = 'my tickets';
    }
    $this->hint($canvas, $app, $area, $keys + ['ctrl+n' => 'alias', 'esc' => 'cancel']);
  }

  /**
   * Draws the command line.
   */
  protected function command(Canvas $canvas, App $app): void {
    $area = $this->dialog($canvas, 90, 18, 'Command');
    $x = $area->left();
    $muted = $this->theme->style('muted');
    $this->field($canvas, $app->input, $x, $area->top(), $area->width);
    [$command] = CommandLine::split($app->input->value);
    $entry = $app->selectedEntry();
    if (isset(CommandLine::COMMANDS[$command])) {
      $canvas->text($x + 2, $area->top() + 1, $command . ' ' . CommandLine::COMMANDS[$command][0], $muted, $area->width - 2);
    }
    if ($entry && in_array($command, ['comment', 'edit', 'delete', 'alias'], TRUE)) {
      $canvas->parts($x + 2, $area->top() + 2, [
        ['for ', $muted],
        [$entry->key, $this->theme->ticket($entry->key)],
        [' ' . $entry->title, $muted],
      ], $area->width - 2);
    }
    $suggestions = $app->suggestions();
    $height = $area->height - 6;
    $offset = static::offset($app->suggestion ?? 0, count($suggestions), $height);
    foreach (array_slice($suggestions, $offset, $height) as $i => [, $label, $description]) {
      $y = $area->top() + 4 + $i;
      $selected = $offset + $i === $app->suggestion;
      $label_width = $description === '' ? $area->width - 2 : 14;
      $canvas->text($x + 2, $y, $label, $this->theme->style('text', $selected), $label_width - 1);
      $canvas->text($x + 2 + $label_width, $y, $description, $muted, $area->width - 2 - $label_width);
      $this->mark($canvas, $x, $y, $area->width, $selected);
    }
    $this->hint($canvas, $app, $area, ['enter' => 'run', 'tab' => 'complete', '↑↓' => 'history', 'esc' => 'cancel']);
  }

  /**
   * Draws the comment dialog.
   */
  protected function comment(Canvas $canvas, App $app): void {
    $remaining = count($app->sheet->uncommented());
    $title = $remaining > 1 ? sprintf('What did you do?  %d to go', $remaining) : 'What did you do?';
    $area = $this->dialog($canvas, 80, 8, $title);
    $this->subject($canvas, $app, $area);
    $this->field($canvas, $app->input, $area->left(), $area->top() + 3, $area->width);
    $this->hint($canvas, $app, $area, [
      'enter' => $remaining > 1 ? 'next' : 'save and check',
      'tab' => 'fill in suggestion',
      'esc' => 'cancel',
    ]);
  }

  /**
   * Draws the alias dialog.
   */
  protected function alias(Canvas $canvas, App $app): void {
    $area = $this->dialog($canvas, 80, 9, 'Alias');
    $canvas->text($area->left(), $area->top(), $app->aliasKey, $this->theme->ticket($app->aliasKey), $area->width);
    $canvas->text($area->left(), $area->top() + 1, $app->aliasTitle, $this->theme->style('text', TRUE), $area->width);
    $this->field($canvas, $app->input, $area->left(), $area->top() + 3, $area->width);
    $canvas->text($area->left() + 2, $area->top() + 4, 'Separate several with spaces, or leave empty for none', $this->theme->style('muted'), $area->width - 2);
    $this->hint($canvas, $app, $area, ['enter' => 'save', 'esc' => 'cancel']);
  }

  /**
   * Draws the dialog for changing an entry's comment and time.
   */
  protected function edit(Canvas $canvas, App $app): void {
    $area = $this->dialog($canvas, 80, 10, 'Edit');
    $this->subject($canvas, $app, $area);
    foreach ([['Comment', $app->input], ['Time', $app->editTime]] as $i => [$label, $input]) {
      $focused = $i === $app->editField;
      $y = $area->top() + 3 + $i;
      $canvas->text($area->left(), $y, $label, $this->theme->style($focused ? 'text' : 'muted', $focused));
      $this->field($canvas, $input, $area->left() + 9, $y, $area->width - 9, $focused);
    }
    $entry = $app->sheet->entry($app->target);
    if ($entry && trim($app->editTime->value) !== '') {
      try {
        $seconds = TimeSheet::parseDuration($app->editTime->value, $entry->seconds());
        $change = sprintf('%s → %s', App::duration($entry->seconds()), App::duration($seconds));
        $canvas->text($area->left() + 11, $area->top() + 5, $change, $this->theme->style('good', TRUE), $area->width - 11);
      }
      catch (\InvalidArgumentException) {
        // Probably still typing. It's explained if they press enter.
      }
    }
    $suggest = $app->editField === 0 && $app->input->canComplete();
    $this->hint($canvas, $app, $area, [
      'enter' => 'save',
      'tab' => $suggest ? 'fill in suggestion' : 'next field',
      '↑↓' => 'choose field',
      'esc' => 'cancel',
    ]);
  }

  /**
   * Draws the confirmation before deleting an entry.
   */
  protected function delete(Canvas $canvas, App $app): void {
    $area = $this->dialog($canvas, 80, 9, 'Delete this entry?', 'bad');
    $this->subject($canvas, $app, $area);
    $entry = $app->sheet->entry($app->target);
    if ($entry) {
      $canvas->text($area->left(), $area->top() + 2, $entry->comment(), $this->theme->style('muted'), $area->width);
      $warning = $entry->isRunning() ? 'Its timer will stop. This cannot be undone.' : 'This cannot be undone.';
      $canvas->text($area->left(), $area->top() + 4, $warning, $this->theme->style('warn'), $area->width);
    }
    $this->hint($canvas, $app, $area, ['y' => 'delete', 'esc' => 'keep it']);
  }

  /**
   * Draws the entry that a dialog is about.
   */
  protected function subject(Canvas $canvas, App $app, Area $area): void {
    if (!$entry = $app->sheet->entry($app->target)) {
      return;
    }
    $day = $entry->startedSince(TimeSheet::midnight()) ? '' : date('l j M, ', $entry->slot->getStart());
    $canvas->parts($area->left(), $area->top(), [
      [$entry->key, $this->theme->ticket($entry->key)],
      ['  ' . $day . App::duration($entry->seconds()), $this->theme->style('muted')],
    ], $area->width);
    $canvas->text($area->left(), $area->top() + 1, $entry->title, $this->theme->style('text', TRUE), $area->width);
  }

  /**
   * Draws what is about to be sent.
   */
  protected function review(Canvas $canvas, App $app): void {
    $entries = array_values(array_filter($app->sheet->unsent(), fn (Entry $entry) => !$entry->isTooShort()));
    $short = count($app->sheet->unsent()) - count($entries);
    $missing = count($app->sheet->uncommented());
    $running = $app->sheet->running();
    $area = $this->dialog($canvas, 96, count($entries) + 8, $missing ? sprintf('Recap: %d of %d still need a comment', $missing, count($entries)) : 'Ready to send');
    $height = max(1, $area->height - 6);
    $visible = count($entries) > $height ? $height - 1 : $height;
    $y = $area->top();
    $total = 0;
    foreach ($entries as $i => $entry) {
      $total += $entry->roundedSeconds();
      if ($i >= $visible) {
        continue;
      }
      $canvas->text($area->left(), $y, $entry->key, $this->theme->ticket($entry->key), 11);
      $day = $entry->startedSince(TimeSheet::midnight()) ? '' : date('D j M', $entry->slot->getStart()) . '  ';
      $canvas->parts($area->left() + 12, $y, $entry->needsComment() ? [
        ['comment?  ', $this->theme->style('warn')],
        [$entry->title, $this->theme->style('muted')],
      ] : [
        [$entry->comment(), $this->theme->style()],
      ], $area->width - 22 - strlen($day));
      $canvas->textRight($area->right() - 8, $y, $day, $this->theme->style('warn'));
      $canvas->textRight($area->right(), $y, App::duration($entry->roundedSeconds()), $this->theme->style('text', TRUE));
      $y++;
    }
    if (count($entries) > $visible) {
      $canvas->text($area->left(), $y++, sprintf('and %d more', count($entries) - $visible), $this->theme->style('muted'));
    }
    $y++;
    $canvas->text($area->left(), $y, 'Total, to the nearest 15 minutes', $this->theme->style('muted'), $area->width - 10);
    $canvas->textRight($area->right(), $y, App::duration($total), $this->theme->style('good', TRUE));
    $notes = [];
    if ($running) {
      $notes[] = sprintf('The timer on %s will be stopped.', $running->key);
    }
    if ($short) {
      $notes[] = sprintf('%d under 7m30s will be skipped.', $short);
    }
    $canvas->text($area->left(), $y + 1, implode(' ', $notes), $this->theme->style('warn'), $area->width);
    $this->hint($canvas, $app, $area, ['enter' => $missing ? 'add comments' : 'send', 'esc' => 'not yet']);
  }

  /**
   * Draws progress while sending.
   */
  protected function sending(Canvas $canvas, App $app): void {
    [$done, $total, $key] = $app->progress;
    $area = $this->dialog($canvas, 60, 5, 'Sending');
    $canvas->text($area->left(), $area->top(), sprintf('%s  (%d of %d)', $key, $done + 1, $total), $this->theme->style('text', TRUE), $area->width);
    $filled = (int) round($done / max(1, $total) * $area->width);
    $canvas->text($area->left(), $area->top() + 2, str_repeat('━', $filled), $this->theme->style('accent'));
    $canvas->text($area->left() + $filled, $area->top() + 2, str_repeat('─', $area->width - $filled), $this->theme->style('faint'));
  }

  /**
   * Draws how sending went.
   */
  protected function result(Canvas $canvas, App $app): void {
    $result = $app->result;
    $failed = count($result->failures);
    if ($failed) {
      $area = $this->dialog($canvas, 90, 8 + min(8, $failed), sprintf('%d sent, %d failed', $result->sent, $failed), 'bad');
      $y = $area->top();
      foreach (array_slice($result->failures, 0, $area->height - 4) as $failure) {
        $canvas->text($area->left(), $y++, $failure, $this->theme->style(), $area->width);
      }
      $canvas->text($area->left(), $area->bottom() - 3, 'Failed entries are still here, so press ctrl+s to try them again.', $this->theme->style('muted'), $area->width);
      $canvas->text($area->left(), $area->bottom() - 2, 'If it failed part way, check the ticket first to avoid logging it twice.', $this->theme->style('muted'), $area->width);
      $this->keys($canvas, $area->left(), $area->bottom() - 1, ['any key' => 'continue'], $area->width);
      return;
    }
    $area = $this->dialog($canvas, 60, 7, 'Done', 'good');
    $canvas->text($area->left(), $area->top() + 1, $result->sent ? sprintf('%s sent. Nice work!', App::duration($result->seconds)) : 'All clear, nothing was long enough to send.', $this->theme->style('good', TRUE), $area->width);
    $detail = sprintf('%d %s logged', $result->sent, $result->sent === 1 ? 'entry' : 'entries');
    if ($result->skipped) {
      $detail .= sprintf(', %d too short and skipped', $result->skipped);
    }
    $canvas->text($area->left(), $area->top() + 2, $detail . '.', $this->theme->style('muted'), $area->width);
    $this->keys($canvas, $area->left(), $area->bottom() - 1, ['any key' => 'continue'], $area->width);
    if ($result->sent) {
      $this->confetti($canvas, microtime(TRUE) - $app->resultTime, $area);
    }
  }

  /**
   * Draws confetti falling around a dialog.
   */
  protected function confetti(Canvas $canvas, float $elapsed, Area $avoid): void {
    $screen = $canvas->area();
    $shapes = ['▪', '•', '·'];
    for ($i = 0; $i < $screen->width; $i += 4) {
      $seed = crc32('confetti' . $i);
      $speed = 8 + $seed % 12;
      $y = (int) ($elapsed * $speed) - ($seed >> 8) % $screen->height;
      $x = ($seed >> 4) % $screen->width + (int) round(sin($elapsed * 3 + $i));
      $hidden = $x >= $avoid->left() - 2 && $x < $avoid->right() + 2 && $y >= $avoid->top() - 1 && $y <= $avoid->bottom();
      if ($x >= 0 && $y >= 0 && !$hidden) {
        $canvas->text($x, $y, $shapes[$seed % count($shapes)], $this->theme->nth($i), 1);
      }
    }
  }

  /**
   * Draws the help dialog.
   */
  protected function help(Canvas $canvas): void {
    $keys = [
      'n' => 'Start a timer, with a comment and time spent if you like',
      'a' => 'Add time to a ticket without starting a timer',
      'enter' => 'Start or stop the timer on the highlighted entry',
      's' => 'Stop the timer, whatever is highlighted',
      'space' => 'Stop the timer, or resume the highlighted entry',
      'e' => 'Change the comment or time on the highlighted entry',
      'd' => 'Delete the highlighted entry, if it has not been sent',
      'ctrl+s' => 'Finish up: recap, add missing comments, then send',
      'b' => 'See how much of your time is billable, by project',
      ':' => 'Type a command, such as start abc-12 45m Fixing it',
      '↑ ↓' => 'Highlight an entry',
      'q' => 'Quit. The timer keeps running',
    ];
    $area = $this->dialog($canvas, 72, count($keys) + 4, 'Help');
    $y = $area->top();
    foreach ($keys as $key => $description) {
      $canvas->text($area->left(), $y, $key, $this->theme->style('text', TRUE));
      $canvas->text($area->left() + 8, $y++, $description, $this->theme->style(), $area->width - 8);
    }
    $canvas->text($area->left(), $area->bottom() - 1, 'Press any key to go back', $this->theme->style('muted'), $area->width);
  }

  /**
   * Opens a dialog.
   */
  protected function dialog(Canvas $canvas, int $width, int $height, string $title, string $color = 'accent'): Area {
    return $canvas->dialog($width, $height, $title, $this->theme->style($color), $this->theme->style('faint'));
  }

  /**
   * Draws how many rows are out of view.
   */
  protected function more(Canvas $canvas, Area $area, int $offset, int $total, int $height): void {
    $below = $total - $offset - $height;
    if ($offset > 0) {
      $canvas->textRight($area->right() - 2, $area->top(), sprintf(' ↑ %d more ', $offset), $this->theme->style('muted'));
    }
    if ($below > 0) {
      $canvas->textRight($area->right() - 2, $area->bottom() - 1, sprintf(' ↓ %d more ', $below), $this->theme->style('muted'));
    }
  }

  /**
   * Gets the first row to show in order to keep the cursor in view.
   */
  protected static function offset(int $cursor, int $total, int $height): int {
    return max(0, min($cursor - intdiv($height, 2), $total - $height));
  }

}
