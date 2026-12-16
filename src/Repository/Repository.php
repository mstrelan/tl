<?php

namespace Larowlan\Tl\Repository;

use Larowlan\Tl\Slot;

/**
 * Interface for storage of slots.
 */
interface Repository {

  public function getActive() : ?Slot;

  public function latest() : ?Slot;

  public function stop($slot_id = NULL) : ?Slot;

  public function start($ticket_id, $connectorId, $comment = '', $force_continue = FALSE) : ?Slot;

  public function insert($slot, $params = []) : int;

  public function status($date = NULL) : array;

  public function comment($slot_id, $comment);

  public function review($date = NULL, $check = FALSE) : array;

  public function send() : array;

  public function store($entries);

  /**
   * Marks a single slot as sent.
   *
   * Unlike ::store(), this doesn't touch other slots for the same ticket.
   */
  public function storeSlot(int $slot_id, int $entry_id): void;

  /**
   * Gets the most recently worked on tickets, newest first.
   *
   * @return object[]
   *   Records with tid, connector_id and last_start properties.
   */
  public function recentTickets(int $limit = 20): array;

  public function edit($slot_id, int $duration);

  /**
   * Changes when a chunk started.
   */
  public function setChunkStart(int $chunk_id, int $start): void;

  public function frequent() : array;

  public function slot($slot_id) : ?Slot;

  public function combine(Slot $slot1, Slot $slot2);

  public function delete($slot_id);

  public function addAlias($ticket_id, $alias);

  public function removeAlias($ticket_id, $alias);

  public function removeAliasByName(string $alias): int;

  public function removeNamedAliases(array $aliases): int;

  public function findAlias(string $alias): ?object;

  public function updateAlias(string $oldAlias, string $newAlias, $ticketId): void;

  public function loadAlias($alias);

  public function listAliases($filter = '');

  public function totalByTicket($start_timestamp, $end_timestamp = NULL) : array;

}
