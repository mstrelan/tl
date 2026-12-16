<?php

namespace Larowlan\Tl\Tui;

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
   * Comment to offer when there isn't a previous one.
   */
  const DEFAULT_COMMENT = 'Development work';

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
   * Slot ID of the highlighted entry.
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
   * Whether the user is being walked through sending.
   */
  public bool $wrappingUp = FALSE;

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
    $this->refresh();
  }

  /**
   * Draws the current state.
   */
  public function draw(): void {
    $this->display->draw($this->screen->render($this));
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
        Mode::Comment => $this->handleComment($event),
        Mode::Edit => $this->handleEdit($event),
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
   * @return \Larowlan\Tl\Tui\Candidate[]
   *   Matching tickets: exact matches, then aliases that begin with what was
   *   typed, then anything else.
   */
  public function matches(): array {
    $query = mb_strtolower(trim($this->input->value));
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
        KeyCode::Enter => $this->resumeSelected(),
        default => NULL,
      };
      return;
    }
    match ($event->char) {
      'k' => $this->moveSelection(-1),
      'j' => $this->moveSelection(1),
      ' ' => $this->toggle(),
      'n' => $this->openStart(),
      'c' => $this->openComment($this->selectedEntry()),
      'e' => $this->openEdit($this->selectedEntry()),
      'a' => $this->nameSelected(),
      's' => $this->beginWrapUp(),
      'b' => $this->openReport($this->report?->period ?? 'week'),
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
          $rows = count($this->matches()) + ($this->lookup() === NULL ? 0 : 1);
          $this->moveCursor($event->code === KeyCode::Up ? -1 : 1, $rows);
          return;

        case KeyCode::Tab:
          $this->loadAssigned();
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
    if ($this->input->handle($event)) {
      $this->cursor = 0;
    }
  }

  /**
   * Handles keys when commenting.
   */
  protected function handleComment(Event $event): void {
    if ($event instanceof CodedKeyEvent && $event->code === KeyCode::Esc) {
      $this->home();
      return;
    }
    if (!$event instanceof CodedKeyEvent || $event->code !== KeyCode::Enter) {
      $this->input->handle($event);
      return;
    }
    $this->lastComment = $this->input->submitted();
    $this->sheet->comment($this->target, $this->lastComment);
    if ($this->wrappingUp) {
      $this->continueWrapUp();
      return;
    }
    $this->home();
    $this->say('Comment saved.');
  }

  /**
   * Handles keys when changing a duration.
   */
  protected function handleEdit(Event $event): void {
    if ($event instanceof CodedKeyEvent && $event->code === KeyCode::Esc) {
      $this->home();
      return;
    }
    if (!$event instanceof CodedKeyEvent || $event->code !== KeyCode::Enter) {
      $this->message = '';
      $this->input->handle($event);
      return;
    }
    $entry = $this->sheet->entry($this->target);
    $before = $entry->seconds();
    $seconds = TimeSheet::parseDuration($this->input->value, $before);
    $this->sheet->setDuration($entry, $seconds);
    $this->home();
    $this->say(sprintf('Changed %s from %s to %s.', $entry->key, static::duration($before), static::duration($seconds)));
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
      $this->send();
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
    $this->wrappingUp = FALSE;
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
    if ($this->mode === Mode::Start) {
      $this->candidates = $this->sheet->candidates();
    }
    $this->refreshed = microtime(TRUE);
    if (!$this->selectedEntry()) {
      $this->selected = array_key_first($this->sheet->entries());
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
    $running = $this->sheet->running();
    if (!$running) {
      $this->resumeSelected();
      return;
    }
    $this->sheet->stop();
    $this->selected = $running->id();
    $this->say(sprintf('Stopped %s at %s.%s', $running->key, static::duration($running->seconds()), $running->needsComment() ? ' Press c to say what you did.' : ''));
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
    if ($entry->isRunning()) {
      $this->say(sprintf('The timer is already running on %s.', $entry->key));
      return;
    }
    $this->selected = $this->sheet->resume($entry);
    $this->say(sprintf('Timer running on %s.', $entry->key));
  }

  /**
   * Opens the ticket chooser.
   */
  protected function openStart(): void {
    $this->candidates = $this->sheet->candidates();
    $this->assigned = [];
    $this->hasAssigned = FALSE;
    $this->input = new TextInput();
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
   * Starts the timer on the highlighted ticket.
   */
  protected function startChosen(): void {
    $lookup = $this->lookup();
    if ($lookup !== NULL && $this->cursor === 0) {
      $this->wait(sprintf('Looking up %s…', $lookup));
      $slot_id = $this->sheet->startReference($lookup);
    }
    else {
      $candidate = $this->chosen();
      if (!$candidate) {
        $this->say('Type a ticket number, key or alias to start the timer.', TRUE);
        return;
      }
      if ($candidate->connectorId === NULL) {
        $this->wait(sprintf('Looking up %s…', $candidate->ticket));
        $slot_id = $this->sheet->startReference((string) $candidate->ticket);
      }
      else {
        $slot_id = $this->sheet->start($candidate->ticket, $candidate->connectorId);
      }
    }
    $this->selected = $slot_id;
    $this->home();
    $this->say('Timer running.');
  }

  /**
   * Opens the comment dialog.
   */
  protected function openComment(?Entry $entry): void {
    if (!$this->canChange($entry)) {
      return;
    }
    $this->target = $entry->id();
    $this->input = new TextInput($entry->comment(), $this->lastComment ?: static::DEFAULT_COMMENT);
    $this->mode = Mode::Comment;
  }

  /**
   * Gets the highlighted ticket, if it isn't one that has to be looked up.
   */
  protected function chosen(): ?Candidate {
    return $this->matches()[$this->cursor - ($this->lookup() === NULL ? 0 : 1)] ?? NULL;
  }

  /**
   * Opens the alias dialog for the highlighted entry.
   */
  protected function nameSelected(): void {
    if ($entry = $this->selectedEntry()) {
      $this->openAlias($entry->slot->getTicketId(), $entry->key, $entry->title);
    }
  }

  /**
   * Opens the duration dialog.
   */
  protected function openEdit(?Entry $entry): void {
    if (!$this->canChange($entry)) {
      return;
    }
    $this->target = $entry->id();
    $this->input = new TextInput('', '1h30m, 45m, +15m or -15m');
    $this->mode = Mode::Edit;
  }

  /**
   * Checks an entry can be changed, and says why if not.
   */
  protected function canChange(?Entry $entry): bool {
    if (!$entry) {
      $this->say('There are no entries yet. Press n to start a timer.');
      return FALSE;
    }
    if ($entry->isSent()) {
      $this->say('That entry was already sent, so it can no longer be changed.');
      return FALSE;
    }
    return TRUE;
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
    $this->wrappingUp = TRUE;
    $this->continueWrapUp();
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
    $this->wrappingUp = FALSE;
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
    $aliases = array_unique(preg_split('/[\s,]+/', $this->input->value, -1, PREG_SPLIT_NO_EMPTY));
    $current = $this->sheet->aliasesFor($this->aliasTicket, $this->aliasKey);
    foreach (array_diff($aliases, $current) as $alias) {
      // These are the same rules as the alias command.
      if (!preg_match('/^[a-zA-Z0-9_\-.]+$/', $alias)) {
        throw new \InvalidArgumentException('Use only letters, digits, underscores, hyphens and full stops.');
      }
      $target = $this->sheet->aliasTarget($alias);
      if ($target !== NULL && $this->aliasWarned !== $this->input->value) {
        $this->aliasWarned = $this->input->value;
        throw new \RuntimeException(sprintf('"%s" is already %s. Press enter again to move it here.', $alias, $target));
      }
    }
    $this->sheet->setAliases($this->aliasTicket, $this->aliasKey, $aliases);
    $this->closeAlias();
    $this->say($aliases ? sprintf('%s is now %s.', $this->aliasKey, implode(', ', $aliases)) : sprintf('%s has no alias.', $this->aliasKey));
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
