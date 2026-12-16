<?php

namespace Larowlan\Tl\Tests\Tui;

use Larowlan\Tl\Slot;
use Larowlan\Tl\Tests\TlTestBase;
use Larowlan\Tl\Ticket;
use Larowlan\Tl\Tui\App;
use Larowlan\Tl\Tui\Mode;
use Larowlan\Tl\Tui\Report;
use Larowlan\Tl\Tui\SendResult;
use Larowlan\Tl\Tui\Theme;
use Larowlan\Tl\Tui\TimeSheet;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Display\Backend\DummyBackend;
use PhpTui\Tui\DisplayBuilder;
use Psr\Log\NullLogger;

/**
 * Drives the terminal UI with key presses.
 *
 * @group Tui
 */
class AppTest extends TlTestBase {

  /**
   * The app.
   */
  protected App $app;

  /**
   * Where the app is drawn.
   */
  protected DummyBackend $backend;

  /**
   * Ticket IDs that can't be sent.
   */
  protected array $failing = [];

  /**
   * Slot IDs that the backend was asked to send.
   */
  protected array $sent = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $connector = $this->getMockConnector();
    $connector->method('ticketDetails')->willReturnCallback(fn ($id) => new Ticket("[ABC-$id] Ticket $id", $id == 6 ? 2 : 1, $id != 6));
    $connector->method('projectNames')->willReturn(['connector.jira' => [1 => 'Client site', 2 => 'Internal']]);
    $connector->method('spotConnector')->willReturnCallback(fn ($id) => $id === 'ABC-404' ? FALSE : 'connector.jira');
    $connector->method('loadAlias')->willReturnCallback(fn ($id) => str_replace('ABC-', '', $id));
    $connector->method('sendEntry')->willReturnCallback(function (Slot $slot) {
      $this->sent[] = $slot->getId();
      if (in_array($slot->getTicketId(), $this->failing)) {
        throw new \Exception('Offline');
      }
      return 1000 + $slot->getId();
    });
  }

  /**
   * Tests starting, commenting on and stopping a timer.
   */
  public function testTrackTime(): void {
    $this->open();
    $this->assertStringContainsString('No timer running', $this->screen());
    $this->type('n');
    $this->type('abc-12');
    $this->press(KeyCode::Enter);
    $this->assertSame(12, $this->getRepository()->getActive()->getTicketId());
    $this->assertStringContainsString('Ticket 12', $this->screen());

    $this->type('c');
    $this->type('First go');
    $this->press(KeyCode::Enter);
    $this->assertSame('First go', $this->getRepository()->getActive()->getComment());

    // Comments can be changed.
    $this->type('c');
    $this->app->handle(CharKeyEvent::new('u', KeyModifiers::CONTROL));
    $this->type('Better');
    $this->press(KeyCode::Enter);
    $this->assertSame('Better', $this->getRepository()->getActive()->getComment());

    $this->type(' ');
    $this->assertNull($this->getRepository()->getActive());
    $this->type(' ');
    $this->assertSame(1, $this->getRepository()->getActive()->getId());
  }

  /**
   * Tests a ticket that doesn't exist leaves the current timer running.
   */
  public function testUnknownTicket(): void {
    $id = $this->addSlot(5, time() - 600, NULL);
    $this->open();
    $this->type('nabc-404');
    $this->press(KeyCode::Enter);
    $this->assertSame(Mode::Start, $this->app->mode);
    $this->assertStringContainsString('No ticket found for "abc-404"', $this->screen());
    $this->assertSame($id, $this->getRepository()->getActive()->getId());
  }

  /**
   * Tests resuming an unsent entry from an earlier day begins a new one.
   */
  public function testResumeOlderEntry(): void {
    $old = $this->addSlot(5, strtotime('-2 days'), 3600, 'Old work');
    $this->open();
    $this->press(KeyCode::Enter);
    $active = $this->getRepository()->getActive();
    $this->assertNotSame($old, $active->getId());
    $this->assertSame(5, $active->getTicketId());
    $this->assertSame('Old work', $active->getComment());
  }

  /**
   * Tests being prompted for what is missing, then sending.
   */
  public function testSend(): void {
    $ready = $this->addSlot(5, strtotime('-1 day'), 3600, 'Ready');
    $bare = $this->addSlot(6, strtotime('-1 day') + 4000, 3600);
    $short = $this->addSlot(6, strtotime('-1 day') + 8000, 60);
    $this->open();
    $this->type('s');
    $this->assertSame(Mode::Comment, $this->app->mode);
    $this->assertSame($bare, $this->app->target);
    $this->type('Catch up');
    $this->press(KeyCode::Enter);
    $this->assertSame(Mode::Review, $this->app->mode);
    $this->assertStringContainsString('2h 00m', $this->screen());
    $this->assertSame([], $this->sent);

    $this->press(KeyCode::Enter);
    $this->assertSame([$ready, $bare], $this->sent);
    $this->assertStringContainsString('2h 00m sent', $this->screen());
    $repository = $this->getRepository();
    $this->assertSame('Catch up', $repository->slot($bare)->getComment());
    $this->assertSame(1000 + $bare, $repository->slot($bare)->getRemoteEntryId());
    $this->assertSame(0, $repository->slot($short)->getRemoteEntryId());
    $this->assertSame([], $repository->send());
  }

  /**
   * Tests that retrying after a failure doesn't send anything twice.
   */
  public function testSendFailure(): void {
    $good = $this->addSlot(5, strtotime('-1 day'), 3600, 'Good');
    $bad = $this->addSlot(6, strtotime('-1 day') + 4000, 3600, 'Bad');
    $this->failing = [6];
    $this->open();
    // Let the titles load.
    $this->screen();
    $this->type('s');
    $this->press(KeyCode::Enter);
    $this->assertStringContainsString('1 sent, 1 failed', $this->screen());
    $this->assertStringContainsString('ABC-6: Offline', $this->screen());
    $this->assertNull($this->getRepository()->slot($bad)->getRemoteEntryId());

    $this->failing = [];
    $this->press(KeyCode::Enter);
    $this->type('s');
    $this->press(KeyCode::Enter);
    $this->assertSame([$good, $bad, $bad], $this->sent);
    $this->assertSame([], $this->getRepository()->send());
  }

  /**
   * Tests that sending stops the running timer, but only once confirmed.
   */
  public function testSendWhileRunning(): void {
    $id = $this->addSlot(5, time() - 3600, NULL, 'Busy');
    $this->open();
    $this->type('s');
    $this->assertStringContainsString('The timer on ABC-5 will be stopped', $this->screen());
    $this->press(KeyCode::Esc);
    $this->assertNotNull($this->getRepository()->getActive());
    $this->type('s');
    $this->press(KeyCode::Enter);
    $this->assertNull($this->getRepository()->getActive());
    $this->assertSame([$id], $this->sent);
  }

  /**
   * Tests changing the time on a stopped entry.
   */
  public function testEditStopped(): void {
    $id = $this->addSlot(5, strtotime('-1 day'), 3600);
    $this->open();
    foreach (['1h30m' => 5400, '+15' => 6300, '-30m' => 4500, '2:05' => 7500] as $text => $expected) {
      $this->type('e' . $text);
      $this->press(KeyCode::Enter);
      $this->assertSame(Mode::Home, $this->app->mode);
      $this->assertSame($expected, $this->getRepository()->slot($id)->getDuration());
    }
    $this->assertNull($this->getRepository()->getActive());

    // Mistakes change nothing.
    foreach (['', 'soon', '-5h', '25h', '0'] as $text) {
      $this->type('e' . $text);
      $this->press(KeyCode::Enter);
      $this->assertSame(Mode::Edit, $this->app->mode);
      $this->assertTrue($this->app->isError);
      $this->press(KeyCode::Esc);
    }
    $this->assertSame(7500, $this->getRepository()->slot($id)->getDuration());
  }

  /**
   * Tests changing the time on a running entry leaves it running.
   */
  public function testEditRunning(): void {
    // Worked for an hour, then resumed 10 minutes ago.
    $now = time();
    $id = $this->addSlot(5, $now - 90000, 3600, 'Busy');
    $this->getRepository()->start(5, 'connector.jira', 'Busy', $id);
    $this->getRepository()->setChunkStart($this->getRepository()->slot($id)->lastChunk()->getId(), $now - 600);
    $this->open();
    foreach (['1h5m' => 3900, '+1m' => 3960, '20m' => 1200] as $text => $expected) {
      $this->type('e' . $text);
      $this->press(KeyCode::Enter);
      $active = $this->getRepository()->getActive();
      $this->assertSame($id, $active->getId());
      $this->assertEqualsWithDelta($expected, $active->getDuration(), 2);
    }
  }

  /**
   * Tests that a sent entry can't be changed.
   */
  public function testEditSent(): void {
    $id = $this->addSlot(5, time() - 1, 1, 'Done');
    $this->getRepository()->storeSlot($id, 99);
    $this->open();
    $this->type('e');
    $this->assertSame(Mode::Home, $this->app->mode);
    $this->assertStringContainsString('already sent', $this->app->message);
  }

  /**
   * Tests starting a timer by alias.
   */
  public function testStartByAlias(): void {
    $repository = $this->getRepository();
    // Aliases can be for a key or an ID, and for tickets never worked on.
    $repository->addAlias('ABC-7', 'standup');
    $repository->addAlias('ABC-8', 'standards');
    $repository->addAlias(9, 'nine');
    $this->addSlot(8, time() - 600, 60);
    $this->open();
    $this->type('n');
    $screen = $this->screen();
    $this->assertStringContainsString('ABC-7', $screen);
    $this->assertStringNotContainsString('#0', $screen);
    $this->type('standup');
    $this->press(KeyCode::Enter);
    $this->assertSame(7, $repository->getActive()->getTicketId());
    $this->assertStringContainsString('standup', $this->screen());

    foreach (['standa' => 8, 'nine' => 9] as $text => $ticket_id) {
      $this->type('n' . $text);
      $this->press(KeyCode::Enter);
      $this->assertSame($ticket_id, $repository->getActive()->getTicketId());
    }
  }

  /**
   * Tests adding, changing and removing aliases.
   */
  public function testAliases(): void {
    $repository = $this->getRepository();
    $repository->addAlias('ABC-7', 'taken');
    $this->addSlot(5, time() - 600, 60);
    $this->open();
    $this->screen();
    $this->type('afoo');
    $this->press(KeyCode::Enter);
    $this->assertSame('ABC-5', $repository->loadAlias('foo'));

    // Rename.
    $this->type('ad');
    $this->press(KeyCode::Enter);
    $this->assertFalse($repository->loadAlias('foo'));
    $this->assertSame('ABC-5', $repository->loadAlias('food'));

    // Taking another ticket's alias has to be confirmed.
    $this->type('a taken');
    $this->press(KeyCode::Enter);
    $this->assertStringContainsString('already ABC-7', $this->app->message);
    $this->assertSame('ABC-7', $repository->loadAlias('taken'));
    $this->press(KeyCode::Enter);
    $this->assertSame('ABC-5', $repository->loadAlias('taken'));
    $this->assertSame('ABC-5', $repository->loadAlias('food'));

    // Invalid.
    $this->type('a b@d');
    $this->press(KeyCode::Enter);
    $this->assertSame(Mode::Alias, $this->app->mode);
    $this->app->handle(CharKeyEvent::new('u', KeyModifiers::CONTROL));
    $this->press(KeyCode::Enter);
    $this->assertSame([], $repository->listAliases());

    // From the ticket chooser.
    $this->type('n');
    $this->app->handle(CharKeyEvent::new('n', KeyModifiers::CONTROL));
    $this->type('bar');
    $this->press(KeyCode::Enter);
    $this->assertSame(Mode::Start, $this->app->mode);
    $this->assertSame('ABC-5', $repository->loadAlias('bar'));
  }

  /**
   * Tests the billable report.
   */
  public function testReport(): void {
    $monday = strtotime('monday this week');
    $this->addSlot(5, $monday + 60, 3 * 3600);
    $this->addSlot(6, $monday + 120, 3600);
    $this->addSlot(5, $monday - 86400, 7200);
    $this->open();
    $this->type('b');
    $this->load();
    $screen = $this->screen();
    $this->assertStringContainsString('75.0%', $screen);
    $this->assertStringContainsString('Client site', $screen);
    $this->assertStringContainsString('Internal', $screen);
    $this->assertSame([10800, 3600, 0], [$this->app->report->billable, $this->app->report->nonBillable, $this->app->report->unknown]);

    $this->press(KeyCode::Left);
    $this->load();
    $this->assertSame(7200, $this->app->report->seconds());
    $this->assertSame($monday - 7 * 86400, $this->app->report->start->getTimestamp());
    $this->press(KeyCode::Right);
    $this->assertSame($monday, $this->app->report->start->getTimestamp());
    // There is nothing to see in the future.
    $this->press(KeyCode::Right);
    $this->assertSame($monday, $this->app->report->start->getTimestamp());

    // Going back and forth ends up at the same place for every period.
    foreach (array_keys(Report::PERIODS) as $period) {
      $report = $this->app->sheet->report($period);
      $previous = $this->app->sheet->report($period, $report->previous());
      $this->assertLessThanOrEqual(1, abs($report->start->getTimestamp() - $previous->end->getTimestamp()), $period);
      $next = $this->app->sheet->report($period, $previous->next());
      $this->assertEquals($report->start, $next->start, $period);
    }
    $this->press(KeyCode::Esc);
    $this->assertSame(Mode::Home, $this->app->mode);
  }

  /**
   * Finishes loading the report.
   */
  protected function load(): void {
    while ($this->app->report->load()) {
      continue;
    }
  }

  /**
   * Tests every dialog can be drawn at a range of sizes.
   *
   * @dataProvider providerSizes
   */
  public function testSizes(int $width, int $height): void {
    for ($i = 0; $i < 40; $i++) {
      $this->addSlot($i + 1, strtotime('-1 day') + $i, 3600, $i % 2 ? str_repeat('日本語 long ', 20) : NULL);
    }
    $this->open($width, $height);
    foreach (Mode::cases() as $mode) {
      $this->type('b');
      $this->app->mode = $mode;
      $this->app->target = 1;
      $this->app->result = new SendResult();
      $this->app->result->sent = 1;
      $this->assertNotSame('', trim($this->screen()));
      $this->app->result->failures = array_fill(0, 30, 'Failed');
      $this->assertNotSame('', trim($this->screen()));
    }
  }

  /**
   * Data provider for testSizes().
   */
  public static function providerSizes(): array {
    return [[1, 1], [40, 10], [50, 15], [80, 24], [81, 25], [250, 70]];
  }

  /**
   * Opens the app.
   */
  protected function open(int $width = 120, int $height = 40): void {
    $sheet = new TimeSheet($this->getMockConnector(), $this->getRepository(), new NullLogger());
    $this->backend = DummyBackend::fromDimensions($width, $height);
    $this->app = new App($sheet, DisplayBuilder::default($this->backend)->build(), new Theme(TRUE));
  }

  /**
   * Draws the app and gets the text on screen.
   */
  protected function screen(): string {
    // Drawing is what requests some titles.
    $this->app->draw();
    while ($this->app->sheet->resolveNext()) {
      $this->app->sheet->refresh();
    }
    $this->app->draw();
    return $this->backend->toString();
  }

  /**
   * Types some text.
   */
  protected function type(string $text): void {
    foreach (mb_str_split($text) as $char) {
      $this->app->handle(CharKeyEvent::new($char));
    }
  }

  /**
   * Presses a key.
   */
  protected function press(KeyCode $code): void {
    $this->app->handle(CodedKeyEvent::new($code));
  }

  /**
   * Adds a slot, which is left running if it has no duration.
   */
  protected function addSlot(int $ticket_id, int $start, ?int $duration, ?string $comment = NULL): int {
    $repository = $this->getRepository();
    $id = $repository->insert([
      'tid' => $ticket_id,
      'start' => $start,
      'end' => $duration === NULL ? NULL : $start + $duration,
      'connector_id' => ':connector_id',
    ], [':connector_id' => 'connector.jira']);
    if ($comment !== NULL) {
      $repository->comment($id, $comment);
    }
    return $id;
  }

}
