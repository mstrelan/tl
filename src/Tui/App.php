<?php

namespace Larowlan\Tl\Tui;

use Larowlan\Tl\Commands\Alias;
use Larowlan\Tl\Commands\Comment;
use PhpTui\Term\Event;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Display\Display;

/**
 * State and key handling for the terminal UI.
 */
class App {

  /**
   * Selection for the row after the last entry, which begins a new timer.
   */
  const NEW_ROW = 0;

  /**
   * Seconds between checks for changes made by other tl commands.
   */
  const REFRESH_INTERVAL = 2;

  /**
   * Whether to keep going.
   */
  public bool $running = TRUE;

  /**
   * What is being shown.
   */
  public Mode $mode = Mode::Home;

  /**
   * Slot ID of the highlighted entry, or NEW_ROW.
   */
  public ?int $selected = NULL;

  /**
   * Index of the highlighted row in a dialog.
   */
  public int $cursor = 0;

  /**
   * Slot ID of the entry being changed.
   */
  public ?int $target = NULL;

  /**
   * Text field for the open dialog.
   */
  public TextInput $input;

  /**
   * Comment to start a timer with.
   */
  public TextInput $startComment;

  /**
   * Time already spent when starting a timer.
   */
  public TextInput $startSpent;

  /**
   * Index of the field being typed in when starting a timer.
   */
  public int $startField = 0;

  /**
   * New time for the entry being edited, whose comment is in the main field.
   */
  public TextInput $editTime;

  /**
   * Index of the field being typed in when editing: comment, then time.
   */
  public int $editField = 0;

  /**
   * Whether time is being added, rather than a timer started.
   */
  public bool $adding = FALSE;

  /**
   * Index of the suggestion that was last filled in, if any.
   */
  public ?int $suggestion = NULL;

  /**
   * Suggestions being stepped through.
   *
   * @var array<array{string, string, string}>
   */
  protected array $suggestions = [];

  /**
   * Commands typed so far, oldest first.
   *
   * @var string[]
   */
  protected array $history = [];

  /**
   * Position in the history, which is its length when typing a new command.
   */
  protected int $historyIndex = 0;

  /**
   * Progress through sending: number done, total and ticket key.
   *
   * @var array{int, int, string}
   */
  public array $progress = [0, 0, ''];

  /**
   * The outcome of sending.
   */
  public ?SendResult $result = NULL;

  /**
   * When the outcome was first shown.
   */
  public float $resultTime = 0;

  /**
   * Key of the ticket being named.
   */
  public string $aliasKey = '';

  /**
   * Title of the ticket being named.
   */
  public string $aliasTitle = '';

  /**
   * The billable report, once opened.
   */
  public ?Report $report = NULL;

  /**
   * Whether assigned tickets have been loaded.
   */
  public bool $hasAssigned = FALSE;

  /**
   * What the app is waiting on, if anything.
   */
  public string $busy = '';

  /**
   * Message for the user.
   */
  public string $message = '';

  /**
   * Whether the message is an error.
   */
  public bool $isError = FALSE;

  /**
   * When the message should disappear.
   */
  protected float $messageExpires = 0;

  /**
   * Tickets the timer could be started on.
   *
   * @var \Larowlan\Tl\Tui\Candidate[]
   */
  protected array $candidates = [];

  /**
   * Tickets assigned to the user, once loaded.
   *
   * @var \Larowlan\Tl\Tui\Candidate[]
   */
  protected array $assigned = [];

  /**
   * ID or key of the ticket being named.
   */
  protected int|string $aliasTicket = '';

  /**
   * Alias that the user was warned is already in use.
   */
  protected string $aliasWarned = '';

  /**
   * The ticket chooser's text field, while naming a ticket from there.
   */
  protected ?TextInput $chooserInput = NULL;

  /**
   * When a key was last pressed.
   */
  protected float $lastKey = 0;

  /**
   * The last comment entered.
   */
  protected string $lastComment = '';

  /**
   * When entries were last reloaded.
   */
  protected float $refreshed = 0;

  /**
   * Draws the app.
   */
  protected Screen $screen;

  /**
   * Constructs a new App.
   */
  public function __construct(
    public readonly TimeSheet $sheet,
    protected readonly Display $display,
    Theme $theme,
  ) {
    $this->screen = new Screen($theme);
    $this->input = new TextInput();
    $this->editTime = new TextInput();
    $this->startComment = new TextInput();
    $this->startSpent = new TextInput();
    $this->refresh();
  }

  /**
   * Draws the current state.
   */
  public function draw(): void {
    $this->display->draw($this->screen->render($this));
  }

  /**
   * Whether something on screen is moving, so needs to be drawn often.
   */
  public function isAnimating(): bool {
    return $this->mode === Mode::Result && microtime(TRUE) - $this->resultTime < 3;
  }

  /**
   * Does background work.
   *
   * @return bool
   *   TRUE if something may have changed.
   */
  public function tick(): bool {
    $changed = FALSE;
    if ($this->message !== '' && microtime(TRUE) > $this->messageExpires) {
      $this->message = '';
      $changed = TRUE;
    }
    if (microtime(TRUE) - $this->refreshed > static::REFRESH_INTERVAL) {
      $this->refresh();
      $changed = TRUE;
    }
    // Looking up titles can be slow, so don't get in the way of typing.
    if (microtime(TRUE) - $this->lastKey > 0.3 && $this->sheet->resolveNext()) {
      $this->refresh();
      $changed = TRUE;
    }
    if ($this->mode === Mode::Report && microtime(TRUE) - $this->lastKey > 0.1 && $this->report->load()) {
      $changed = TRUE;
    }
    return $changed;
  }

  /**
   * Responds to a key press.
   */
  public function handle(Event $event): void {
    if ($event instanceof CharKeyEvent && $event->char === 'c' && $event->modifiers & KeyModifiers::CONTROL) {
      $this->running = FALSE;
      return;
    }
    if (!$event instanceof CharKeyEvent && !$event instanceof CodedKeyEvent) {
      return;
    }
    $this->lastKey = microtime(TRUE);
    try {
      match ($this->mode) {
        Mode::Home => $this->handleHome($event),
        Mode::Start => $this->handleStart($event),
        Mode::Command => $this->handleCommand($event),
        Mode::Comment => $this->handleComment($event),
        Mode::Edit => $this->handleEdit($event),
        Mode::Delete => $this->handleDelete($event),
        Mode::Alias => $this->handleAlias($event),
        Mode::Review => $this->handleReview($event),
        Mode::Report => $this->handleReport($event),
        Mode::Result, Mode::Help => $this->home(),
        Mode::Sending => NULL,
      };
    }
    catch (\Throwable $e) {
      $this->say($e->getMessage() ?: get_class($e), TRUE);
    }
    $this->busy = '';
  }

  /**
   * Gets the highlighted entry.
   */
  public function selectedEntry(): ?Entry {
    return $this->sheet->entry($this->selected);
  }

  /**
   * Gets the tickets matching what has been typed.
   *
   * @param string|null $query
   *   What to look for, if not what is in the text field.
   *
   * @return \Larowlan\Tl\Tui\Candidate[]
   *   Matching tickets: exact matches, then aliases that begin with what was
   *   typed, then anything else.
   */
  public function matches(?string $query = NULL): array {
    $query = mb_strtolower(trim($query ?? $this->input->value));
    $terms = preg_split('/\s+/', $query, -1, PREG_SPLIT_NO_EMPTY);
    if (!$terms) {
      return $this->candidates();
    }
    $exact = $prefixed = $others = [];
    foreach ($this->candidates() as $candidate) {
      if ($this->isExact($candidate, $query)) {
        $exact[] = $candidate;
        continue;
      }
      foreach ($candidate->aliases as $alias) {
        if (str_starts_with(mb_strtolower($alias), $query)) {
          $prefixed[] = $candidate;
          continue 2;
        }
      }
      $text = [...$this->describe($candidate, FALSE), ...$candidate->aliases, $candidate->status];
      $haystack = mb_strtolower(implode(' ', $text));
      foreach ($terms as $term) {
        if (!str_contains($haystack, $term)) {
          continue 2;
        }
      }
      $others[] = $candidate;
    }
    return [...$exact, ...$prefixed, ...$others];
  }

  /**
   * Gets the ticket number or key to look up, if that is what was typed.
   */
  public function lookup(): ?string {
    $query = trim($this->input->value);
    if (!preg_match('/^#?(\d+|[a-z][a-z0-9_]*-\d+)$/i', $query, $matches)) {
      return NULL;
    }
    foreach ($this->candidates as $candidate) {
      if ($this->isExact($candidate, mb_strtolower($query))) {
        return NULL;
      }
    }
    return $matches[1];
  }

  /**
   * Gets the rows of the ticket chooser.
   *
   * @return array<string|\Larowlan\Tl\Tui\Candidate>
   *   Anything to look up, then the matching tickets.
   */
  public function rows(): array {
    $lookup = $this->lookup();
    return [...($lookup === NULL ? [] : [$lookup]), ...$this->matches()];
  }

  /**
   * Gets a ticket's key and title.
   *
   * @return array{string, string}
   *   Key and title.
   */
  public function describe(Candidate $candidate, bool $look_up = TRUE): array {
    return $this->sheet->describe($candidate->ticket, $candidate->connectorId, $look_up);
  }

  /**
   * Shows a message for a few seconds.
   */
  public function say(string $message, bool $is_error = FALSE): void {
    $this->message = $message;
    $this->isError = $is_error;
    $this->messageExpires = microtime(TRUE) + ($is_error ? 10 : 5);
  }

  /**
   * Gets the fields for starting a timer: ticket, comment and time spent.
   *
   * @return \Larowlan\Tl\Tui\TextInput[]
   *   Text fields.
   */
  public function startFields(): array {
    return [$this->input, $this->startComment, $this->startSpent];
  }

  /**
   * Formats seconds for people.
   */
  public static function duration(int $seconds): string {
    $minutes = intdiv($seconds, 60);
    return $minutes < 60 ? $minutes . 'm' : sprintf('%dh %02dm', intdiv($minutes, 60), $minutes % 60);
  }

  /**
   * Handles keys on the main screen.
   */
  protected function handleHome(Event $event): void {
    if ($event instanceof CodedKeyEvent) {
      match ($event->code) {
        KeyCode::Up => $this->moveSelection(-1),
        KeyCode::Down => $this->moveSelection(1),
        KeyCode::PageUp => $this->moveSelection(-10),
        KeyCode::PageDown => $this->moveSelection(10),
        KeyCode::Enter => $this->selectedEntry()?->isRunning() ? $this->stop() : $this->resumeSelected(),
        default => NULL,
      };
      return;
    }
    if ($event->modifiers & KeyModifiers::CONTROL) {
      if ($event->char === 's') {
        $this->beginWrapUp();
      }
      return;
    }
    match ($event->char) {
      'k' => $this->moveSelection(-1),
      'j' => $this->moveSelection(1),
      ' ' => $this->toggle(),
      'n' => $this->openStart(),
      'e', 'c' => $this->openEdit($this->selectedEntry()),
      'd' => $this->openDelete($this->selectedEntry()),
      'a' => $this->openStart(TRUE),
      's' => $this->stop(),
      'b' => $this->openReport($this->report?->period ?? 'week'),
      ':' => $this->openCommand(),
      '?', 'h' => $this->mode = Mode::Help,
      'q' => $this->running = FALSE,
      default => NULL,
    };
  }

  /**
   * Handles keys when choosing a ticket.
   */
  protected function handleStart(Event $event): void {
    if ($event instanceof CodedKeyEvent) {
      switch ($event->code) {
        case KeyCode::Esc:
          $this->home();
          return;

        case KeyCode::Up:
        case KeyCode::Down:
          $this->moveCursor($event->code === KeyCode::Up ? -1 : 1, count($this->rows()));
          return;

        case KeyCode::Tab:
          $this->startField = ($this->startField + 1) % count($this->startFields());
          return;

        case KeyCode::BackTab:
          $this->startField = ($this->startField + count($this->startFields()) - 1) % count($this->startFields());
          return;

        case KeyCode::Enter:
          $this->startChosen();
          return;

        default:
      }
    }
    elseif ($event->char === 'n' && $event->modifiers & KeyModifiers::CONTROL) {
      $candidate = $this->chosen();
      if ($candidate) {
        $this->openAlias($candidate->ticket, ...$this->describe($candidate));
      }
      return;
    }
    elseif ($event->char === 't' && $event->modifiers & KeyModifiers::CONTROL) {
      $this->loadAssigned();
      return;
    }
    if ($this->startFields()[$this->startField]->handle($event)) {
      $this->message = '';
      if ($this->startField === 0) {
        $this->cursor = 0;
      }
    }
  }

  /**
   * Handles keys when adding a missing comment before sending.
   */
  protected function handleComment(Event $event): void {
    if ($event instanceof CodedKeyEvent && $event->code === KeyCode::Esc) {
      $this->home();
      return;
    }
    if ($event instanceof CodedKeyEvent && $event->code === KeyCode::Tab) {
      $this->input->complete();
      return;
    }
    if (!$event instanceof CodedKeyEvent || $event->code !== KeyCode::Enter) {
      $this->input->handle($event);
      return;
    }
    $this->lastComment = $this->input->submitted();
    $this->sheet->comment($this->target, $this->lastComment);
    $this->continueWrapUp();
  }

  /**
   * Handles keys when changing an entry's comment and time.
   */
  protected function handleEdit(Event $event): void {
    $field = $this->editField === 0 ? $this->input : $this->editTime;
    $code = $event instanceof CodedKeyEvent ? $event->code : NULL;
    switch ($code) {
      case KeyCode::Esc:
        $this->message = '';
        $this->home();
        return;

      case KeyCode::Tab:
        if ($this->editField === 0 && $field->canComplete()) {
          $field->complete();
          return;
        }
        $this->editField = 1 - $this->editField;
        return;

      case KeyCode::BackTab:
      case KeyCode::Up:
      case KeyCode::Down:
        $this->editField = 1 - $this->editField;
        return;

      case KeyCode::Enter:
        $this->saveEdit();
        return;

      default:
    }
    $this->message = '';
    $field->handle($event);
  }

  /**
   * Saves whatever was changed on an entry.
   */
  protected function saveEdit(): void {
    $entry = $this->sheet->entry($this->target);
    if (!$entry) {
      $this->home();
      $this->say('That entry was deleted.');
      return;
    }
    $messages = [];
    // This goes first because it can fail.
    if (trim($this->editTime->value) !== '') {
      $messages[] = $this->changeDuration($entry, $this->editTime->value);
    }
    $comment = trim($this->input->value);
    if ($comment !== $entry->comment()) {
      $this->lastComment = $comment ?: $this->lastComment;
      $this->sheet->comment($entry->id(), $comment);
      $messages[] = $comment === '' ? 'Comment removed.' : 'Comment saved.';
    }
    $this->home();
    $this->say(implode(' ', $messages) ?: 'Nothing was changed.');
  }

  /**
   * Changes the time on an entry to what the user typed.
   *
   * @return string
   *   A message saying what changed.
   */
  protected function changeDuration(Entry $entry, string $text): string {
    $before = $entry->seconds();
    $seconds = TimeSheet::parseDuration($text, $before);
    $this->sheet->setDuration($entry, $seconds);
    return sprintf('Changed %s from %s to %s.', $entry->key, static::duration($before), static::duration($seconds));
  }

  /**
   * Handles keys when confirming a deletion.
   */
  protected function handleDelete(Event $event): void {
    if ($event instanceof CodedKeyEvent) {
      if ($event->code === KeyCode::Esc) {
        $this->home();
      }
      return;
    }
    if ($event->char === 'n') {
      $this->home();
      return;
    }
    if ($event->char !== 'y') {
      return;
    }
    $entry = $this->sheet->entry($this->target);
    if (!$entry) {
      $this->home();
      $this->say('That entry was already deleted.');
      return;
    }
    $ids = array_keys($this->sheet->entries());
    $index = (int) array_search($entry->id(), $ids, TRUE);
    $this->sheet->delete($entry);
    // Highlight whatever takes its place.
    $this->selected = $ids[$index + 1] ?? $ids[$index - 1] ?? NULL;
    $this->home();
    $this->say(sprintf('Deleted %s from %s.', static::duration($entry->seconds()), $entry->key));
  }

  /**
   * Handles keys when confirming what will be sent.
   */
  protected function handleReview(Event $event): void {
    if (!$event instanceof CodedKeyEvent) {
      return;
    }
    if ($event->code === KeyCode::Esc) {
      $this->home();
    }
    elseif ($event->code === KeyCode::Enter) {
      $this->sheet->uncommented() ? $this->continueWrapUp() : $this->send();
    }
  }

  /**
   * Handles keys on the billable report.
   */
  protected function handleReport(Event $event): void {
    $periods = array_keys(Report::PERIODS);
    $index = (int) array_search($this->report->period, $periods, TRUE);
    if ($event instanceof CodedKeyEvent) {
      match ($event->code) {
        KeyCode::Left => $this->openReport($this->report->period, $this->report->previous()),
        KeyCode::Right => ($next = $this->report->next()) && $this->openReport($this->report->period, $next),
        KeyCode::Tab => $this->openReport($periods[($index + 1) % count($periods)]),
        KeyCode::BackTab => $this->openReport($periods[($index + count($periods) - 1) % count($periods)]),
        KeyCode::Up => $this->moveCursor(-1, count($this->report->projects())),
        KeyCode::Down => $this->moveCursor(1, count($this->report->projects())),
        KeyCode::Esc => $this->home(),
        default => NULL,
      };
      return;
    }
    match ($event->char) {
      'd' => $this->openReport('day'),
      'w' => $this->openReport('week'),
      'f' => $this->openReport('fortnight'),
      'm' => $this->openReport('month'),
      'y' => $this->openReport('year'),
      'b', 'q' => $this->home(),
      default => NULL,
    };
  }

  /**
   * Opens the billable report.
   */
  protected function openReport(string $period, ?\DateTime $date = NULL): void {
    $this->report = $this->sheet->report($period, $date);
    $this->cursor = 0;
    $this->mode = Mode::Report;
  }

  /**
   * Returns to the main screen.
   */
  protected function home(): void {
    $this->mode = Mode::Home;
    $this->target = NULL;
    $this->refresh();
  }

  /**
   * Reloads entries, keeping the selection valid.
   */
  protected function refresh(): void {
    try {
      $this->sheet->refresh();
    }
    catch (\Exception $e) {
      $this->say($e->getMessage(), TRUE);
    }
    if ($this->mode === Mode::Start || $this->mode === Mode::Command) {
      $this->candidates = $this->sheet->candidates();
    }
    $this->refreshed = microtime(TRUE);
    if (!$this->selectedEntry() && ($this->selected !== static::NEW_ROW || !$this->sheet->entries())) {
      $this->selected = $this->sheet->running()?->id() ?? array_key_last($this->sheet->entries());
    }
  }

  /**
   * Says what the app is about to wait on.
   */
  protected function wait(string $busy): void {
    $this->busy = $busy;
    $this->draw();
  }

  /**
   * Moves the highlighted entry.
   */
  protected function moveSelection(int $by): void {
    $ids = array_keys($this->sheet->entries());
    if ($ids) {
      $ids[] = static::NEW_ROW;
      $index = (int) array_search($this->selected, $ids, TRUE);
      $this->selected = $ids[max(0, min(count($ids) - 1, $index + $by))];
    }
  }

  /**
   * Moves the highlighted row in a dialog.
   */
  protected function moveCursor(int $by, int $rows): void {
    $this->cursor = max(0, min($rows - 1, $this->cursor + $by));
  }

  /**
   * Stops the timer, or resumes the highlighted entry if it isn't running.
   */
  protected function toggle(): void {
    $this->sheet->running() ? $this->stop() : $this->resumeSelected();
  }

  /**
   * Stops the timer, whatever is highlighted.
   */
  protected function stop(): void {
    $running = $this->sheet->running();
    if (!$running) {
      $this->say('There is no timer running.');
      return;
    }
    $this->sheet->stop();
    $this->selected = $running->id();
    $this->say(sprintf('Stopped %s at %s.%s', $running->key, static::duration($running->seconds()), $running->needsComment() ? ' Press e to say what you did.' : ''));
  }

  /**
   * Puts the timer on the highlighted entry.
   */
  protected function resumeSelected(): void {
    $entry = $this->selectedEntry();
    if (!$entry) {
      $this->openStart();
      return;
    }
    $this->selected = $this->sheet->resume($entry);
    $this->say(sprintf('Timer running on %s.', $entry->key));
  }

  /**
   * Opens the ticket chooser, to start a timer or to add time.
   */
  protected function openStart(bool $adding = FALSE): void {
    $this->adding = $adding;
    $this->candidates = $this->sheet->candidates();
    $this->assigned = [];
    $this->hasAssigned = FALSE;
    $this->input = new TextInput('', 'Alias, ticket number, or search recent tickets');
    $this->startComment = new TextInput('', 'Optional');
    $this->startSpent = new TextInput('', $adding ? 'Such as 45m or 1h30m' : 'Optional, such as 45m or 1h30m');
    $this->startField = 0;
    $this->message = '';
    $this->cursor = 0;
    $this->mode = Mode::Start;
  }

  /**
   * Adds assigned tickets to the chooser.
   */
  protected function loadAssigned(): void {
    if ($this->hasAssigned) {
      return;
    }
    $this->wait('Loading your assigned tickets…');
    $this->assigned = $this->sheet->assigned();
    $this->hasAssigned = TRUE;
    $this->cursor = 0;
  }

  /**
   * Starts the timer on, or adds time to, the highlighted ticket.
   */
  protected function startChosen(): void {
    $comment = trim($this->startComment->value);
    $spent = trim($this->startSpent->value);
    $candidate = $this->chosen();
    $reference = $candidate ? (string) $candidate->ticket : $this->lookup();
    if ($reference === NULL) {
      $this->startField = 0;
      throw new \InvalidArgumentException('Type a ticket number, key or alias.');
    }
    if ($this->adding && $spent === '') {
      $this->startField = 2;
      throw new \InvalidArgumentException('Enter how long it took, such as 45m or 1h30m.');
    }
    $this->track($candidate, $reference, $spent, $comment);
  }

  /**
   * Starts the timer on, or adds time to, a ticket.
   *
   * @param \Larowlan\Tl\Tui\Candidate|null $candidate
   *   The ticket, if it is a known one.
   * @param string $reference
   *   What to look up if it isn't.
   * @param string $spent
   *   Time spent, as typed. Required when adding.
   * @param string $comment
   *   Comment, if any.
   */
  protected function track(?Candidate $candidate, string $reference, string $spent, string $comment): void {
    // Find mistakes before waiting on the network.
    $seconds = $spent === '' ? 0 : TimeSheet::parseDuration($spent, 0);
    if ($candidate && $candidate->connectorId !== NULL) {
      $ticket = [(int) $candidate->ticket, $candidate->connectorId];
    }
    else {
      $this->wait(sprintf('Looking up %s…', $reference));
      $ticket = $this->sheet->resolve($reference);
    }
    $this->selected = $this->adding ? $this->sheet->add(...$ticket, spent: $seconds, comment: $comment) : $this->sheet->start(...$ticket, comment: $comment, spent: $seconds);
    $this->lastComment = $comment ?: $this->lastComment;
    $this->home();
    if ($this->adding) {
      $this->say(sprintf('Added %s to %s.', static::duration($seconds), $this->selectedEntry()->key));
      return;
    }
    $this->say($seconds ? sprintf('Timer running from %s.', static::duration($seconds)) : 'Timer running.');
  }

  /**
   * Opens the command line.
   */
  protected function openCommand(): void {
    $this->candidates = $this->sheet->candidates();
    $this->assigned = [];
    $this->aliasWarned = '';
    $this->message = '';
    $this->historyIndex = count($this->history);
    $this->setCommand('');
    $this->mode = Mode::Command;
  }

  /**
   * Replaces what is on the command line.
   */
  protected function setCommand(string $line): void {
    $this->input = new TextInput($line, 'Type a command');
    $this->suggestion = NULL;
  }

  /**
   * Handles keys on the command line.
   */
  protected function handleCommand(Event $event): void {
    $code = $event instanceof CodedKeyEvent ? $event->code : NULL;
    switch ($code) {
      case KeyCode::Esc:
        $this->message = '';
        $this->home();
        return;

      case KeyCode::Up:
      case KeyCode::Down:
        $index = $this->historyIndex + ($code === KeyCode::Up ? -1 : 1);
        $this->historyIndex = max(0, min(count($this->history), $index));
        $this->setCommand($this->history[$this->historyIndex] ?? '');
        return;

      case KeyCode::Tab:
      case KeyCode::BackTab:
        $this->completeCommand($code === KeyCode::Tab ? 1 : -1);
        return;

      case KeyCode::Enter:
        $this->runCommand();
        return;

      default:
    }
    if ($this->input->handle($event)) {
      $this->suggestion = NULL;
      $this->message = '';
    }
  }

  /**
   * Fills in the next or previous suggestion.
   */
  protected function completeCommand(int $by): void {
    $suggestions = $this->suggestions();
    if (!$suggestions) {
      return;
    }
    $index = $this->suggestion === NULL ? ($by > 0 ? 0 : count($suggestions) - 1) : ($this->suggestion + $by + count($suggestions)) % count($suggestions);
    $this->setCommand($suggestions[$index][0]);
    if (count($suggestions) > 1) {
      // Keep offering the same ones until something else is typed.
      $this->suggestions = $suggestions;
      $this->suggestion = $index;
    }
  }

  /**
   * Gets ways to complete the command line.
   *
   * @return array<array{string, string, string}>
   *   The completed line, a label and a description.
   */
  public function suggestions(): array {
    if ($this->suggestion !== NULL) {
      return $this->suggestions;
    }
    [$command, $arguments] = CommandLine::split($this->input->value);
    $suggestions = [];
    if ($arguments === NULL) {
      foreach (CommandLine::COMMANDS as $name => [$usage, $description]) {
        if (str_starts_with($name, $command)) {
          $suggestions[] = [$name . ($usage ? ' ' : ''), $name, $description];
        }
      }
      return $suggestions;
    }
    if (in_array($command, ['start', 'add'], TRUE) && !preg_match('/\s/', $arguments)) {
      foreach (array_slice($this->matches($arguments), 0, 10) as $candidate) {
        [$key, $title] = $this->describe($candidate);
        $aliases = array_filter($candidate->aliases, fn (string $alias) => str_starts_with(mb_strtolower($alias), mb_strtolower($arguments)));
        $name = reset($aliases) ?: $key;
        $suggestions[] = ["$command $name ", $name, $name === $key ? $title : "$key $title"];
      }
      return $suggestions;
    }
    $options = match ($command) {
      'comment' => array_unique(array_filter([
        $this->selectedEntry()?->comment() ?? '',
        $this->lastComment,
        Comment::DEFAULT_COMMENT,
      ])),
      'billable' => array_keys(Report::PERIODS),
      default => [],
    };
    foreach ($options as $option) {
      if (str_starts_with(mb_strtolower($option), mb_strtolower($arguments))) {
        $suggestions[] = ["$command $option", $option, ''];
      }
    }
    return $suggestions;
  }

  /**
   * Runs what is on the command line.
   *
   * Mistakes throw an exception, which leaves the command line open.
   */
  protected function runCommand(): void {
    $line = trim($this->input->value);
    if ($line === '') {
      $this->home();
      return;
    }
    if (end($this->history) !== $line) {
      $this->history[] = $line;
    }
    $this->historyIndex = count($this->history);
    $this->message = '';
    [$command, $arguments] = CommandLine::split($line);
    $arguments = trim($arguments ?? '');
    if (!isset(CommandLine::COMMANDS[$command])) {
      throw new \InvalidArgumentException(sprintf('There is no "%s" command.', $command));
    }
    if ($arguments !== '' && CommandLine::COMMANDS[$command][0] === '') {
      throw new \InvalidArgumentException(sprintf('Nothing can follow "%s".', $command));
    }
    $entry = $this->selectedEntry();
    match ($command) {
      'start', 'add' => $this->commandTrack($command === 'add', $arguments),
      'stop' => $this->stop(),
      'comment' => $arguments === '' ? $this->openEdit($entry) : $this->commandComment($entry, $arguments),
      'edit' => $arguments === '' ? $this->openEdit($entry, 1) : $this->commandEdit($entry, $arguments),
      'delete' => $this->openDelete($entry),
      'alias' => $this->commandAlias($entry, $arguments),
      'send' => $this->beginWrapUp(),
      'billable' => $this->commandBillable($arguments),
      'help' => $this->mode = Mode::Help,
      'quit' => $this->running = FALSE,
    };
    if ($this->mode === Mode::Command) {
      $this->home();
    }
  }

  /**
   * Runs the start and add commands.
   */
  protected function commandTrack(bool $adding, string $arguments): void {
    if ($arguments === '') {
      $this->openStart($adding);
      return;
    }
    [$reference, $spent, $comment] = CommandLine::splitEntry($arguments);
    if ($adding && $spent === '') {
      throw new \InvalidArgumentException('Put the time after the ticket, such as 45m or 1h30m.');
    }
    $this->adding = $adding;
    $known = array_filter($this->candidates(), fn (Candidate $candidate) => $this->isExact($candidate, mb_strtolower($reference)));
    $candidate = reset($known) ?: NULL;
    $this->track($candidate, $candidate ? (string) $candidate->ticket : $reference, $spent, $comment);
  }

  /**
   * Runs the comment command.
   */
  protected function commandComment(?Entry $entry, string $comment): void {
    if ($this->canChange($entry)) {
      $this->lastComment = $comment;
      $this->sheet->comment($entry->id(), $comment);
      $this->say('Comment saved.');
    }
  }

  /**
   * Runs the edit command.
   */
  protected function commandEdit(?Entry $entry, string $time): void {
    if ($this->canChange($entry)) {
      $this->say($this->changeDuration($entry, $time));
    }
  }

  /**
   * Runs the alias command, which keeps any aliases the ticket already has.
   */
  protected function commandAlias(?Entry $entry, string $arguments): void {
    if (!$entry) {
      $this->sayNoEntry();
      return;
    }
    $ticket = $entry->slot->getTicketId();
    if ($arguments === '') {
      $this->openAlias($ticket, $entry->key, $entry->title);
      return;
    }
    $this->aliasTicket = $ticket;
    $this->aliasKey = $entry->key;
    $aliases = preg_split('/[\s,]+/', $arguments, -1, PREG_SPLIT_NO_EMPTY);
    $this->say($this->saveAliases([...$this->sheet->aliasesFor($ticket, $entry->key), ...$aliases]));
  }

  /**
   * Runs the billable command.
   */
  protected function commandBillable(string $period): void {
    $period = strtolower($period) ?: 'week';
    if (!isset(Report::PERIODS[$period])) {
      throw new \InvalidArgumentException(sprintf('Choose from %s.', implode(', ', array_keys(Report::PERIODS))));
    }
    $this->openReport($period);
  }

  /**
   * Asks for a missing comment before sending.
   */
  protected function openComment(Entry $entry): void {
    $this->target = $entry->id();
    $this->message = '';
    $this->input = $this->commentInput($entry);
    $this->mode = Mode::Comment;
  }

  /**
   * Gets a text field for an entry's comment, suggesting the last one entered.
   */
  protected function commentInput(Entry $entry): TextInput {
    return new TextInput($entry->comment(), $this->lastComment ?: Comment::DEFAULT_COMMENT);
  }

  /**
   * Gets the highlighted ticket, if it isn't one that has to be looked up.
   */
  protected function chosen(): ?Candidate {
    $row = $this->rows()[$this->cursor] ?? NULL;
    return $row instanceof Candidate ? $row : NULL;
  }

  /**
   * Opens the dialog for changing an entry's comment and time.
   */
  protected function openEdit(?Entry $entry, int $field = 0): void {
    if (!$this->canChange($entry)) {
      return;
    }
    $this->target = $entry->id();
    $this->message = '';
    $this->input = $this->commentInput($entry);
    $this->editTime = new TextInput('', sprintf('%s, or enter 1h30m, +15m or -15m', static::duration($entry->seconds())));
    $this->editField = $field;
    $this->mode = Mode::Edit;
  }

  /**
   * Asks whether to delete an entry.
   */
  protected function openDelete(?Entry $entry): void {
    if (!$this->canChange($entry)) {
      return;
    }
    $this->target = $entry->id();
    $this->message = '';
    $this->mode = Mode::Delete;
  }

  /**
   * Checks an entry can be changed, and says why if not.
   */
  protected function canChange(?Entry $entry): bool {
    if (!$entry) {
      $this->sayNoEntry();
      return FALSE;
    }
    if ($entry->isSent()) {
      $this->say('That entry was already sent, so it can no longer be changed or deleted.');
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Says why there is no highlighted entry.
   */
  protected function sayNoEntry(): void {
    $this->say($this->sheet->entries() ? 'Highlight an entry first.' : 'There are no entries yet. Press n to start a timer.');
  }

  /**
   * Starts walking the user through sending.
   */
  protected function beginWrapUp(): void {
    $this->refresh();
    if (!$this->sheet->unsent()) {
      $this->say('Nothing to send. You are all caught up.');
      return;
    }
    $this->message = '';
    // This starts with a recap, which shows what still needs a comment.
    $this->mode = Mode::Review;
  }

  /**
   * Asks for the next missing comment, or for confirmation if there are none.
   */
  protected function continueWrapUp(): void {
    if ($uncommented = $this->sheet->uncommented()) {
      $this->openComment($uncommented[0]);
      return;
    }
    $this->mode = Mode::Review;
  }

  /**
   * Stops the timer and sends everything.
   */
  protected function send(): void {
    $this->sheet->stop();
    if ($this->sheet->uncommented()) {
      // The running entry has only just become long enough to be sent.
      $this->continueWrapUp();
      return;
    }
    $this->mode = Mode::Sending;
    try {
      $this->result = $this->sheet->send(function (int $done, int $total, Entry $entry) {
        $this->progress = [$done, $total, $entry->key];
        $this->draw();
      });
    }
    catch (\Throwable $e) {
      $this->home();
      throw $e;
    }
    $this->resultTime = microtime(TRUE);
    $this->mode = Mode::Result;
  }

  /**
   * Checks if a ticket is exactly what was typed.
   */
  protected function isExact(Candidate $candidate, string $query): bool {
    [$key] = $this->describe($candidate, FALSE);
    return in_array($query, array_map('mb_strtolower', [(string) $candidate->ticket, $key, ...$candidate->aliases]), TRUE);
  }

  /**
   * Gets every ticket that could be chosen.
   *
   * @return \Larowlan\Tl\Tui\Candidate[]
   *   Assigned tickets if they have been loaded, then the rest.
   */
  protected function candidates(): array {
    $known = [];
    foreach ($this->assigned as $candidate) {
      $known[$this->describe($candidate, FALSE)[0]] = TRUE;
    }
    $others = array_filter($this->candidates, fn (Candidate $candidate) => !isset($known[$this->describe($candidate, FALSE)[0]]));
    return [...$this->assigned, ...$others];
  }

  /**
   * Opens the alias dialog.
   */
  protected function openAlias(int|string $ticket, string $key, string $title): void {
    $this->aliasTicket = $ticket;
    $this->aliasKey = $key;
    $this->aliasTitle = $title;
    $this->aliasWarned = '';
    $this->chooserInput = $this->mode === Mode::Start ? $this->input : NULL;
    $aliases = $this->sheet->aliasesFor($ticket, $key);
    $this->input = new TextInput(implode(' ', $aliases));
    $this->mode = Mode::Alias;
  }

  /**
   * Handles keys when naming a ticket.
   */
  protected function handleAlias(Event $event): void {
    if ($event instanceof CodedKeyEvent && $event->code === KeyCode::Esc) {
      $this->closeAlias();
      return;
    }
    if (!$event instanceof CodedKeyEvent || $event->code !== KeyCode::Enter) {
      $this->message = '';
      $this->input->handle($event);
      return;
    }
    $message = $this->saveAliases(preg_split('/[\s,]+/', $this->input->value, -1, PREG_SPLIT_NO_EMPTY));
    $this->closeAlias();
    $this->say($message);
  }

  /**
   * Replaces the aliases of the ticket being named.
   *
   * @return string
   *   A message saying what the aliases are now.
   */
  protected function saveAliases(array $aliases): string {
    $aliases = array_unique($aliases);
    $current = $this->sheet->aliasesFor($this->aliasTicket, $this->aliasKey);
    foreach (array_diff($aliases, $current) as $alias) {
      if (Alias::validateAliasName($alias) !== NULL) {
        // The alias command's own message is too long for the dialog.
        throw new \InvalidArgumentException('Use only letters, digits, underscores, hyphens and full stops.');
      }
      $target = $this->sheet->aliasTarget($alias);
      if ($target !== NULL && $this->aliasWarned !== $this->input->value) {
        $this->aliasWarned = $this->input->value;
        throw new \RuntimeException(sprintf('"%s" is already %s. Press enter again to move it here.', $alias, $target));
      }
    }
    $this->sheet->setAliases($this->aliasTicket, $this->aliasKey, $aliases);
    return $aliases ? sprintf('%s is now %s.', $this->aliasKey, implode(', ', $aliases)) : sprintf('%s has no alias.', $this->aliasKey);
  }

  /**
   * Goes back to wherever the alias dialog was opened from.
   */
  protected function closeAlias(): void {
    $this->message = '';
    if (!$this->chooserInput) {
      $this->home();
      return;
    }
    $this->input = $this->chooserInput;
    $this->mode = Mode::Start;
    $this->refresh();
  }

}
