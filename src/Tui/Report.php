<?php

namespace Larowlan\Tl\Tui;

use Larowlan\Tl\Connector\ConnectorManager;
use Larowlan\Tl\DateHelper;
use Larowlan\Tl\Repository\Repository;

/**
 * Billable time over a period.
 *
 * Every ticket has to be looked up to find out if it is billable. That could
 * need a lot of requests, so it is done a little at a time by ::load().
 */
class Report {

  /**
   * Labels for the available periods.
   */
  const PERIODS = [
    'day' => 'Day',
    'week' => 'Week',
    'fortnight' => 'Fortnight',
    'month' => 'Month',
    'year' => 'Year',
    'financial' => 'Financial year',
  ];

  /**
   * When the period starts.
   */
  public readonly \DateTime $start;

  /**
   * When the period ends.
   */
  public readonly \DateTime $end;

  /**
   * Number of tickets in the period.
   */
  public readonly int $total;

  /**
   * Seconds on billable tickets.
   */
  public int $billable = 0;

  /**
   * Seconds on non-billable tickets.
   */
  public int $nonBillable = 0;

  /**
   * Seconds on tickets that could not be looked up.
   */
  public int $unknown = 0;

  /**
   * IDs of tickets that could not be looked up.
   *
   * @var int[]
   */
  public array $unknownTickets = [];

  /**
   * Tickets that are yet to be looked up.
   *
   * @var array<array{int, string, int}>
   */
  protected array $pending = [];

  /**
   * Seconds keyed by connector ID, project ID and whether it's billable.
   *
   * @var array<string, array<string, array<int, int>>>
   */
  protected array $projects = [];

  /**
   * Project names keyed by connector ID and project ID, or NULL until loaded.
   */
  protected ?array $names = NULL;

  /**
   * Constructs a new Report.
   */
  public function __construct(
    protected readonly ConnectorManager $connector,
    Repository $repository,
    public readonly string $period,
    ?\DateTime $date,
    public readonly float $target,
  ) {
    [$this->start, $this->end] = DateHelper::period($period, $date ? clone $date : NULL);
    foreach ($repository->totalByTicket($this->start->getTimestamp(), $this->end->getTimestamp()) as $connector_id => $tickets) {
      foreach ($tickets as $ticket_id => $seconds) {
        $this->pending[] = [$ticket_id, $connector_id, (int) $seconds];
      }
    }
    $this->total = count($this->pending);
  }

  /**
   * Looks up as many tickets as it can in a moment.
   *
   * @return bool
   *   TRUE if there was something to look up.
   */
  public function load(): bool {
    if ($this->names !== NULL) {
      return FALSE;
    }
    $until = microtime(TRUE) + 0.05;
    while ($this->pending && microtime(TRUE) < $until) {
      [$ticket_id, $connector_id, $seconds] = array_shift($this->pending);
      try {
        $ticket = $this->connector->ticketDetails($ticket_id, $connector_id);
      }
      catch (\Throwable) {
        $ticket = NULL;
      }
      if (!$ticket) {
        $this->unknown += $seconds;
        $this->unknownTickets[] = $ticket_id;
        continue;
      }
      $billable = (int) $ticket->isBillable();
      if ($billable) {
        $this->billable += $seconds;
      }
      else {
        $this->nonBillable += $seconds;
      }
      $project_id = (string) $ticket->getProjectId();
      $this->projects[$connector_id][$project_id][$billable] = ($this->projects[$connector_id][$project_id][$billable] ?? 0) + $seconds;
    }
    if (!$this->pending) {
      try {
        $this->names = $this->projects ? $this->connector->projectNames() : [];
      }
      catch (\Throwable) {
        $this->names = [];
      }
    }
    return TRUE;
  }

  /**
   * Has everything been looked up.
   */
  public function isLoaded(): bool {
    return $this->names !== NULL;
  }

  /**
   * Gets the number of tickets looked up so far.
   */
  public function done(): int {
    return $this->total - count($this->pending);
  }

  /**
   * Gets the total seconds looked up so far.
   */
  public function seconds(): int {
    return $this->billable + $this->nonBillable + $this->unknown;
  }

  /**
   * Gets time by project, billable ones first and then by the most time.
   *
   * @return array<array{name: string, billable: bool, seconds: int}>
   *   Projects.
   */
  public function projects(): array {
    $rows = [];
    foreach ($this->projects as $connector_id => $projects) {
      foreach ($projects as $project_id => $totals) {
        foreach ($totals as $billable => $seconds) {
          $rows[] = [
            'name' => (string) ($this->names[$connector_id][$project_id] ?? "Project ID $project_id"),
            'billable' => (bool) $billable,
            'seconds' => $seconds,
          ];
        }
      }
    }
    $rank = fn (array $row) => [$row['billable'], $row['seconds']];
    usort($rows, fn (array $a, array $b) => $rank($b) <=> $rank($a));
    return $rows;
  }

  /**
   * Gets a date in the previous period.
   */
  public function previous(): \DateTime {
    // DateHelper::startOfWeek() goes back too far if given a Sunday.
    $weekly = in_array($this->period, ['week', 'fortnight'], TRUE);
    return (clone $this->start)->modify($weekly ? '-7 days' : '-1 day');
  }

  /**
   * Gets a date in the next period, or NULL if that is in the future.
   */
  public function next(): ?\DateTime {
    $next = (clone $this->end)->modify('+1 second');
    if ($next->getTimestamp() > time()) {
      return NULL;
    }
    // Fortnights end with the week that the date is in.
    return $this->period === 'fortnight' ? $next->modify('+7 days') : $next;
  }

}
