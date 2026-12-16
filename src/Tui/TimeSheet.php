<?php

namespace Larowlan\Tl\Tui;

use Larowlan\Tl\Chunk;
use Larowlan\Tl\Connector\ConnectorManager;
use Larowlan\Tl\Input;
use Larowlan\Tl\Repository\Repository;
use Larowlan\Tl\Slot;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Everything the terminal UI can do with time entries.
 *
 * Ticket titles may need a network request, so they are only fetched by
 * ::resolveNext().
 */
class TimeSheet {

  /**
   * An arbitrarily early date, used to find everything that is unsent.
   */
  const ALL = '19780101';

  /**
   * Entries keyed by slot ID, in the order they were entered.
   *
   * @var \Larowlan\Tl\Tui\Entry[]
   */
  protected array $entries = [];

  /**
   * Ticket titles keyed by connector and ticket ID.
   *
   * @var string[]
   */
  protected array $titles = [];

  /**
   * Tickets waiting for a title, keyed as per titles.
   *
   * @var array<array{int|string, string|null}>
   */
  protected array $unresolved = [];

  /**
   * Aliases keyed by ticket.
   *
   * Tickets are whatever was given when adding the alias, so this could be a
   * ticket ID or a key.
   *
   * @var array<string, string[]>
   */
  protected array $aliases = [];

  /**
   * Constructs a new TimeSheet.
   */
  public function __construct(
    protected readonly ConnectorManager $connector,
    protected readonly Repository $repository,
    protected readonly LoggerInterface $logger,
    protected readonly array $config = [],
  ) {}

  /**
   * Reloads entries from the database.
   */
  public function refresh(): void {
    $this->aliases = [];
    foreach ($this->repository->listAliases() as $alias) {
      $this->aliases[strtoupper($alias->tid)][] = $alias->alias;
    }
    $slots = $this->repository->review(static::ALL);
    foreach ($this->repository->status() as $slot) {
      if ($slot->getRemoteEntryId() !== NULL) {
        $slots[] = $slot;
      }
    }
    usort($slots, fn (Slot $a, Slot $b) => $a->getId() <=> $b->getId());
    $this->entries = [];
    foreach ($slots as $slot) {
      [$key, $title] = $this->describe($slot->getTicketId(), $slot->getConnectorId());
      $this->entries[$slot->getId()] = new Entry($slot, $key, $title, $this->aliasesFor($slot->getTicketId(), $key));
    }
  }

  /**
   * Gets today's entries plus anything older that is unsent.
   *
   * @return \Larowlan\Tl\Tui\Entry[]
   *   Entries keyed by slot ID.
   */
  public function entries(): array {
    return $this->entries;
  }

  /**
   * Gets one entry.
   */
  public function entry(?int $id): ?Entry {
    return $this->entries[$id] ?? NULL;
  }

  /**
   * Gets the entry with the timer running.
   */
  public function running(): ?Entry {
    foreach ($this->entries as $entry) {
      if ($entry->isRunning()) {
        return $entry;
      }
    }
    return NULL;
  }

  /**
   * Gets entries that have not been sent.
   *
   * @return \Larowlan\Tl\Tui\Entry[]
   *   Entries keyed by slot ID.
   */
  public function unsent(): array {
    return array_filter($this->entries, fn (Entry $entry) => !$entry->isSent());
  }

  /**
   * Gets the seconds worked today.
   */
  public function secondsToday(): int {
    $total = 0;
    foreach ($this->entries as $entry) {
      foreach ($entry->spansSince(static::midnight()) as [$start, $end]) {
        $total += $end - $start;
      }
    }
    return $total;
  }

  /**
   * Gets the seconds in a full working day.
   */
  public function targetSeconds(): int {
    return (int) (((float) ($this->config['hours_per_day'] ?? 8) ?: 8) * 3600);
  }

  /**
   * Gets a report of billable time.
   *
   * @param string $period
   *   A key of Report::PERIODS.
   * @param \DateTime|null $date
   *   A date in the period, or NULL for the current one.
   */
  public function report(string $period, ?\DateTime $date = NULL): Report {
    return new Report($this->connector, $this->repository, $period, $date, (float) ($this->config['billable_percentage'] ?? 0.8));
  }

  /**
   * Gets the timestamp at which today started.
   */
  public static function midnight(): int {
    return mktime(0, 0, 0);
  }

  /**
   * Looks up one missing title.
   *
   * @return bool
   *   TRUE if there was something to look up.
   */
  public function resolveNext(): bool {
    if ($this->unresolved) {
      $cid = array_key_first($this->unresolved);
      [$ticket_id, $connector_id] = $this->unresolved[$cid];
      unset($this->unresolved[$cid]);
      try {
        $connector_id ??= $this->spotConnector($ticket_id);
        $ticket = $connector_id ? $this->connector->ticketDetails($ticket_id, $connector_id) : NULL;
        $this->titles[$cid] = $ticket ? (string) $ticket->getTitle() : 'Ticket not found';
      }
      catch (\Throwable $e) {
        $this->logger->error($e->getMessage());
        $this->titles[$cid] = 'Title unavailable';
      }
      return TRUE;
    }
    return FALSE;
  }

  /**
   * Gets a ticket's key and title, queueing a lookup if it isn't known.
   *
   * @return array{string, string}
   *   Key and title.
   */
  public function describe(int|string $ticket, ?string $connector_id, bool $look_up = TRUE): array {
    $cid = $connector_id . ':' . $ticket;
    if (!isset($this->titles[$cid])) {
      if ($look_up) {
        $this->unresolved[$cid] = [$ticket, $connector_id];
      }
      return [is_numeric($ticket) ? '#' . $ticket : $ticket, '…'];
    }
    // Jira titles are prefixed with their key.
    if (preg_match('/^\[([^\]]+)\]\s*(.*)$/s', $this->titles[$cid], $matches)) {
      return [$matches[1], $matches[2]];
    }
    return [is_numeric($ticket) ? '#' . $ticket : $ticket, $this->titles[$cid]];
  }

  /**
   * Gets the aliases for a ticket.
   *
   * @return string[]
   *   Aliases.
   */
  public function aliasesFor(int|string $ticket, string $key): array {
    $references = array_unique([strtoupper((string) $ticket), strtoupper($key)]);
    return array_merge(...array_map(fn (string $reference) => $this->aliases[$reference] ?? [], $references));
  }

  /**
   * Gets what an alias points to, or NULL if it isn't in use.
   */
  public function aliasTarget(string $alias): ?string {
    $existing = $this->repository->findAlias($alias);
    return $existing ? (string) $existing->tid : NULL;
  }

  /**
   * Replaces the aliases for a ticket.
   *
   * @param int|string $ticket
   *   Ticket ID or key.
   * @param string $key
   *   Ticket key, as returned by ::describe().
   * @param string[] $aliases
   *   Aliases. Any already in use are moved to this ticket.
   */
  public function setAliases(int|string $ticket, string $key, array $aliases): void {
    $existing = $this->aliasesFor($ticket, $key);
    $this->repository->removeNamedAliases(array_diff($existing, $aliases));
    // Prefer the key, as that's what people recognise in tl alias --list.
    $reference = str_starts_with($key, '#') ? $ticket : $key;
    foreach (array_diff($aliases, $existing) as $alias) {
      if ($this->repository->findAlias($alias)) {
        $this->repository->updateAlias($alias, $alias, $reference);
      }
      else {
        $this->repository->addAlias($reference, $alias);
      }
    }
    $this->refresh();
  }

  /**
   * Gets tickets to offer when starting a timer.
   *
   * @return \Larowlan\Tl\Tui\Candidate[]
   *   Recent tickets, followed by any others that have an alias.
   */
  public function candidates(): array {
    $candidates = [];
    $remaining = $this->aliases;
    foreach ($this->repository->recentTickets(30) as $recent) {
      [$key] = $this->describe((int) $recent->tid, $recent->connector_id);
      $candidates[] = new Candidate((int) $recent->tid, $recent->connector_id, $this->aliasesFor((int) $recent->tid, $key));
      unset($remaining[$recent->tid], $remaining[strtoupper($key)]);
    }
    foreach ($remaining as $reference => $aliases) {
      $candidates[] = new Candidate((string) $reference, NULL, $aliases);
    }
    return $candidates;
  }

  /**
   * Fetches open tickets assigned to the user.
   *
   * @return \Larowlan\Tl\Tui\Candidate[]
   *   Assigned tickets.
   */
  public function assigned(): array {
    $candidates = [];
    foreach ($this->connector->assigned('me') ?: [] as $name => $projects) {
      $connector_id = 'connector.' . strtolower($name);
      foreach ($projects ?: [] as $tickets) {
        foreach ($tickets as $ticket_id => $ticket) {
          if (!is_numeric($ticket_id)) {
            // Redmine appends a row with the number of results.
            continue;
          }
          $this->titles[$connector_id . ':' . $ticket_id] = (string) $ticket['title'];
          $candidates[] = new Candidate((int) $ticket_id, $connector_id, $this->aliasesFor((int) $ticket_id, $this->describe((int) $ticket_id, $connector_id)[0]), (string) $ticket['status']);
        }
      }
    }
    return $candidates;
  }

  /**
   * Finds the ticket that the user typed.
   *
   * @param string $reference
   *   Ticket number, key or alias.
   *
   * @return array{int, string}
   *   Ticket ID and connector ID.
   */
  public function resolve(string $reference): array {
    $reference = ltrim(trim($reference), '#');
    $ticket_id = $this->repository->loadAlias($reference) ?: strtoupper($reference);
    $connector_id = $this->spotConnector($ticket_id);
    if (!$connector_id) {
      throw new \RuntimeException(sprintf('No ticket found for "%s".', $reference));
    }
    $ticket_id = $this->connector->loadAlias($ticket_id, $connector_id) ?: $ticket_id;
    if (!ctype_digit((string) $ticket_id)) {
      throw new \RuntimeException(sprintf('Could not look up "%s". Are you online?', $reference));
    }
    return [(int) $ticket_id, $connector_id];
  }

  /**
   * Adds time up until now, without affecting any timer.
   *
   * @return int
   *   Slot ID.
   */
  public function add(int $ticket_id, string $connector_id, int $spent, string $comment = ''): int {
    static::checkSpent($spent);
    $now = time();
    $slot_id = $this->create($ticket_id, $connector_id, $comment, $now - $spent, $now);
    $this->logger->info(sprintf('Added slot %d for ticket %d', $slot_id, $ticket_id));
    $this->refresh();
    return $slot_id;
  }

  /**
   * Starts the timer on a ticket, stopping any other.
   *
   * Carries on with today's entry for the ticket if it has no comment yet. If
   * there is a comment or time spent then it always begins a new entry, so that
   * they don't change what was already tracked.
   *
   * @param int $ticket_id
   *   Ticket ID.
   * @param string $connector_id
   *   Connector ID.
   * @param string $comment
   *   Comment to begin with, if any.
   * @param int $spent
   *   Seconds already spent.
   *
   * @return int
   *   Slot ID.
   */
  public function start(int $ticket_id, string $connector_id, string $comment = '', int $spent = 0): int {
    static::checkSpent($spent);
    $this->refresh();
    if ($comment !== '' || $spent) {
      return $this->insert($ticket_id, $connector_id, $comment, $spent);
    }
    foreach (array_reverse($this->unsent()) as $entry) {
      $slot = $entry->slot;
      if ($slot->getTicketId() === $ticket_id && $slot->getConnectorId() === $connector_id && $entry->needsComment() && $entry->startedSince(static::midnight())) {
        return $this->resume($entry);
      }
    }
    return $this->insert($ticket_id, $connector_id);
  }

  /**
   * Picks an entry back up, stopping any other.
   *
   * Sent entries can't be changed, and time is logged against the day that an
   * entry began, so for those and older ones this begins a new entry.
   *
   * @return int
   *   Slot ID.
   */
  public function resume(Entry $entry): int {
    $slot = $entry->slot;
    if ($entry->isRunning()) {
      return $slot->getId();
    }
    if ($entry->isSent() || !$entry->startedSince(static::midnight())) {
      return $this->insert($slot->getTicketId(), $slot->getConnectorId(), $entry->comment());
    }
    $this->stop();
    $this->repository->start($slot->getTicketId(), $slot->getConnectorId(), $slot->getComment(), $slot->getId());
    $this->logger->info(sprintf('Continued slot %d for ticket %d', $slot->getId(), $slot->getTicketId()));
    $this->refresh();
    return $slot->getId();
  }

  /**
   * Stops the timer, or all of them if there is somehow more than one.
   *
   * @return \Larowlan\Tl\Slot|null
   *   The last one stopped, if any.
   */
  public function stop(): ?Slot {
    $slot = NULL;
    while ($stopped = $this->repository->stop()) {
      $slot = $stopped;
      $this->logger->info(sprintf('Stopped slot %d for ticket %d', $slot->getId(), $slot->getTicketId()));
    }
    $this->refresh();
    return $slot;
  }

  /**
   * Comments on an entry, replacing any existing comment.
   */
  public function comment(int $slot_id, string $comment): void {
    $this->repository->comment($slot_id, trim($comment));
    $this->refresh();
  }

  /**
   * Works out the duration that the user typed.
   *
   * @param string $text
   *   A duration such as 1h30m, 1:30, 1.5 or 45m. A number on its own is hours.
   *   With a leading + or - it is relative to the current duration, and a whole
   *   number on its own is minutes.
   * @param int $current
   *   Current duration in seconds.
   *
   * @return int
   *   Duration in seconds.
   *
   * @throws \InvalidArgumentException
   *   If it isn't a usable duration.
   */
  public static function parseDuration(string $text, int $current): int {
    $text = strtolower(trim($text));
    $sign = preg_match('/^[+-]/', $text) ? $text[0] : '';
    $text = trim(ltrim($text, '+-'));
    if ($sign && ctype_digit($text)) {
      $text .= 'm';
    }
    $text = preg_replace('/^(\d+):([0-5]\d)$/', '$1h$2m', $text);
    try {
      $seconds = $text === '' ? 0 : Input::parseInterval($text);
    }
    catch (\InvalidArgumentException) {
      $seconds = 0;
    }
    if ($seconds <= 0) {
      throw new \InvalidArgumentException('Enter a time such as 1h30m, 45m, +15m or -15m.');
    }
    $seconds = match ($sign) {
      '+' => $current + $seconds,
      '-' => $current - $seconds,
      default => $seconds,
    };
    if ($seconds < 60 || $seconds > 86400) {
      throw new \InvalidArgumentException('The time must be between 1 minute and 24 hours.');
    }
    return $seconds;
  }

  /**
   * Changes how long was spent on an entry.
   *
   * If its timer is running then it keeps running, from the new duration.
   */
  public function setDuration(Entry $entry, int $seconds): void {
    // Chunks only have their own IDs when a slot is loaded individually.
    $slot = $this->repository->slot($entry->id());
    if (!$slot->isOpen()) {
      $this->repository->edit($slot->getId(), $seconds);
    }
    else {
      $chunk = $slot->lastChunk();
      $earlier = $slot->getDuration(TRUE) - $chunk->getDuration();
      if ($seconds >= $earlier) {
        foreach ($this->moveStarts($slot, $seconds - $slot->getDuration()) as $chunk_id => $start) {
          $this->repository->setChunkStart($chunk_id, $start);
        }
      }
      else {
        // Some of the time before the timer was resumed has to go too.
        $this->repository->stop($slot->getId());
        $this->repository->edit($slot->getId(), $seconds);
        $this->repository->start($slot->getTicketId(), $slot->getConnectorId(), $slot->getComment(), $slot->getId());
      }
    }
    $this->logger->info(sprintf('Changed slot %d to %d seconds', $slot->getId(), $seconds));
    $this->refresh();
  }

  /**
   * Works out which chunks have to start earlier to add time to a slot.
   *
   * The gap before each chunk is filled before moving on to the one before it,
   * so that chunks never overlap or change order.
   *
   * @param \Larowlan\Tl\Slot $slot
   *   Slot to add time to.
   * @param int $seconds
   *   Seconds to add. If negative, the last chunk starts later instead.
   *
   * @return int[]
   *   New start times, keyed by chunk ID.
   *
   * @throws \RuntimeException
   *   If time from today would end up on an earlier day.
   */
  protected function moveStarts(Slot $slot, int $seconds): array {
    $starts = [];
    $chunks = $slot->getChunks();
    usort($chunks, fn (Chunk $a, Chunk $b) => $b->getStart() <=> $a->getStart());
    foreach ($chunks as $i => $chunk) {
      $previous = $chunks[$i + 1] ?? NULL;
      $move = $previous ? min($seconds, max(0, $chunk->getStart() - $previous->getEnd())) : $seconds;
      $start = $chunk->getStart() - $move;
      if ($start < static::midnight() && $chunk->getStart() >= static::midnight()) {
        throw new \RuntimeException('That is longer than today has been so far.');
      }
      $starts[$chunk->getId()] = $start;
      $seconds -= $move;
      if (!$seconds) {
        break;
      }
    }
    return $starts;
  }

  /**
   * Deletes an entry and its time.
   */
  public function delete(Entry $entry): void {
    if (!$this->repository->delete($entry->id())) {
      throw new \RuntimeException('That entry has already been sent or deleted.');
    }
    $this->logger->info(sprintf('Deleted slot %d', $entry->id()));
    $this->refresh();
  }

  /**
   * Gets entries that can't be sent until they have a comment.
   *
   * @return \Larowlan\Tl\Tui\Entry[]
   *   Entries, oldest first.
   */
  public function uncommented(): array {
    return array_values(array_filter($this->unsent(), fn (Entry $entry) => $entry->needsComment() && !$entry->isTooShort()));
  }

  /**
   * Sends everything that is unsent.
   *
   * Each entry is marked as sent as soon as the backend accepts it, so after a
   * failure it is only the failed entries that get sent again.
   *
   * @param callable $progress
   *   Called before each entry, with the number done, the total and the entry.
   */
  public function send(callable $progress): SendResult {
    $this->refresh();
    if ($this->running() || $this->uncommented()) {
      throw new \LogicException('Entries must be stopped and commented before sending.');
    }
    $result = new SendResult();
    $entries = $this->unsent();
    $done = 0;
    foreach ($entries as $entry) {
      $progress($done++, count($entries), $entry);
      $slot = $entry->slot;
      if ($entry->isTooShort()) {
        $this->repository->storeSlot($slot->getId(), 0);
        $result->skipped++;
        continue;
      }
      try {
        $remote_id = $this->connector->sendEntry($slot);
        if (!$remote_id) {
          throw new \RuntimeException('The backend did not accept this entry.');
        }
        $this->repository->storeSlot($slot->getId(), (int) $remote_id);
        $this->logger->info(sprintf('Stored entry for %d, remote id %d', $slot->getTicketId(), $remote_id));
        $result->sent++;
        $result->seconds += $entry->roundedSeconds();
      }
      catch (\Throwable $e) {
        $this->logger->error(sprintf('Sending slot %d for %d failed: %s', $slot->getId(), $slot->getTicketId(), $e->getMessage()));
        $result->failures[$slot->getId()] = $entry->key . ': ' . $e->getMessage();
      }
    }
    $this->refresh();
    return $result;
  }

  /**
   * Finds the backend that has a ticket.
   *
   * @return string|false
   *   Connector ID, the first one if there are several.
   */
  protected function spotConnector(int|string $ticket): string|false {
    $input = new ArrayInput([]);
    $input->setInteractive(FALSE);
    return $this->connector->spotConnector($ticket, $input, new NullOutput());
  }

  /**
   * Begins a new entry, stopping any other.
   */
  protected function insert(int $ticket_id, string $connector_id, string $comment = '', int $spent = 0): int {
    $this->repository->stop();
    $slot_id = $this->create($ticket_id, $connector_id, $comment, time() - $spent);
    $this->logger->info(sprintf('Started slot %d for ticket %d', $slot_id, $ticket_id));
    $this->refresh();
    return $slot_id;
  }

  /**
   * Stores a new entry, which is left running if it has no end.
   */
  protected function create(int $ticket_id, string $connector_id, string $comment, int $start, ?int $end = NULL): int {
    $record = ['tid' => $ticket_id, 'start' => $start, 'end' => $end, 'connector_id' => ':connector_id'];
    $params = [':connector_id' => $connector_id];
    if ($comment !== '') {
      $record['comment'] = ':comment';
      $params[':comment'] = $comment;
    }
    return $this->repository->insert($record, $params);
  }

  /**
   * Checks that time already spent fits in today.
   */
  protected static function checkSpent(int $spent): void {
    if ($spent && time() - $spent < static::midnight()) {
      throw new \RuntimeException('That is longer than today has been so far.');
    }
  }

}
