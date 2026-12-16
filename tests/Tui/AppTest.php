<?php

namespace Larowlan\Tl\Tests\Tui;

use Larowlan\Tl\Commands\Comment;
use Larowlan\Tl\Slot;
use Larowlan\Tl\Tests\TlTestBase;
use Larowlan\Tl\Ticket;
use Larowlan\Tl\Tui\App;
use Larowlan\Tl\Tui\CommandLine;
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
   * Tests starting a timer with a comment and time already spent.
   */
  public function testStartWithDetails(): void {
    $bare = $this->addSlot(12, time() - 60, 60);
    $this->open();
    $this->type('nabc-12');
    $this->press(KeyCode::Tab);
    $this->type('Fixing it');
    $this->press(KeyCode::Tab);

    // Mistakes start nothing, and the keys stay visible.
    foreach (['soon', '24h'] as $text) {
      $this->type($text);
      $this->press(KeyCode::Enter);
      $this->assertSame(Mode::Start, $this->app->mode);
      $this->assertTrue($this->app->isError);
      $screen = $this->screen();
      $this->assertStringContainsString($this->app->message, $screen);
      $this->assertStringContainsString('tab next field', $screen);
      $this->assertNull($this->getRepository()->getActive());
      $this->app->handle(CharKeyEvent::new('u', KeyModifiers::CONTROL));
    }

    $this->type('1m');
    $this->press(KeyCode::Enter);
    $active = $this->getRepository()->getActive();
    // What was already tracked is left alone.
    $this->assertNotSame($bare, $active->getId());
    $this->assertSame(12, $active->getTicketId());
    $this->assertSame('Fixing it', $active->getComment());
    $this->assertEqualsWithDelta(60, $active->getDuration(), 2);
    $this->assertSame(60, $this->getRepository()->slot($bare)->getDuration());

    // Going backwards reaches the last field, and nothing is remembered.
    $this->type('n');
    $this->press(KeyCode::BackTab);
    $this->assertSame(2, $this->app->startField);
    $this->assertSame('', $this->app->startComment->value);
  }

  /**
   * Tests only the running entry is marked in the list.
   */
  public function testRunningMarker(): void {
    $this->addSlot(5, time() - 9000, 600);
    $this->addSlot(6, time() - 600, NULL);
    $this->open();
    $screen = $this->screen();
    $this->assertStringContainsString('● ABC-6', $screen);
    $this->assertSame(1, substr_count($screen, '●'));
    $this->type(' ');
    $this->assertStringNotContainsString('●', $this->screen());
  }

  /**
   * Tests the keys are still listed while there is a message.
   */
  public function testMessageKeepsKeys(): void {
    $this->addSlot(5, time() - 600, NULL);
    $this->open(80, 24);
    $this->type(' ');
    $screen = $this->screen();
    $this->assertStringContainsString('Stopped', $screen);
    $this->assertStringContainsString('n new', $screen);
    $this->assertStringContainsString('q quit', $screen);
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
    $this->app->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
    // There's a recap before asking for anything.
    $this->assertSame(Mode::Review, $this->app->mode);
    $screen = $this->screen();
    $this->assertStringContainsString('1 of 2 still need a comment', $screen);
    $this->assertStringContainsString('comment?  Ticket 6', $screen);
    $this->assertStringContainsString('enter add comments', $screen);
    $this->press(KeyCode::Enter);
    $this->assertSame([], $this->sent);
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
   * Tests that entries show exact and rounded time, and the day only rounded.
   */
  public function testRounding(): void {
    // Rounding each entry gives 30m, but rounding their sum would give 45m.
    $this->addSlot(5, TimeSheet::midnight(), 1320, 'One');
    $this->addSlot(6, TimeSheet::midnight() + 1320, 1320, 'Two');
    $this->addSlot(7, TimeSheet::midnight() + 2640, 420, 'Three');
    $this->open();
    $screen = $this->screen();
    $this->assertSame(2, preg_match_all('/22m → +15m +ready/', $screen));
    $this->assertMatchesRegularExpression('/7m → +0m +too short/', $screen);
    $this->assertStringContainsString('30m of 8h 00m', $screen);
    $this->assertStringContainsString('30m to send', $screen);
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
    $this->app->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
    $this->press(KeyCode::Enter);
    $this->assertStringContainsString('1 sent, 1 failed', $this->screen());
    $this->assertStringContainsString('ABC-6: Offline', $this->screen());
    $this->assertNull($this->getRepository()->slot($bad)->getRemoteEntryId());

    $this->failing = [];
    $this->press(KeyCode::Enter);
    $this->app->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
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
    $this->app->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
    $this->assertStringContainsString('The timer on ABC-5 will be stopped', $this->screen());
    $this->press(KeyCode::Esc);
    $this->assertNotNull($this->getRepository()->getActive());
    $this->app->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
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
      $this->type('e');
      $this->press(KeyCode::Down);
      $this->type($text);
      $this->press(KeyCode::Enter);
      $this->assertSame(Mode::Home, $this->app->mode);
      $this->assertSame($expected, $this->getRepository()->slot($id)->getDuration());
    }
    $this->assertNull($this->getRepository()->getActive());

    // Mistakes change nothing.
    foreach (['soon', '-5h', '25h', '0'] as $text) {
      $this->type('e');
      $this->press(KeyCode::Down);
      $this->type($text);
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
      $this->type('e');
      $this->press(KeyCode::Down);
      $this->type($text);
      $this->press(KeyCode::Enter);
      $active = $this->getRepository()->getActive();
      $this->assertSame($id, $active->getId());
      $this->assertEqualsWithDelta($expected, $active->getDuration(), 2);
    }
  }

  /**
   * Tests adding more time to a running entry than fits since it was resumed.
   */
  public function testEditRunningPastEarlierChunk(): void {
    // Worked for a minute, then resumed a minute ago after a 3 minute break.
    $now = time();
    $id = $this->addSlot(5, $now - 300, 60, 'Busy');
    $this->getRepository()->start(5, 'connector.jira', 'Busy', $id);
    $this->getRepository()->setChunkStart($this->getRepository()->slot($id)->lastChunk()->getId(), $now - 60);
    $this->open();
    $this->type('e');
    $this->press(KeyCode::Down);
    $this->type('10m');
    $this->press(KeyCode::Enter);

    $active = $this->getRepository()->getActive();
    $this->assertTrue($active->isOpen());
    $this->assertEqualsWithDelta(600, $active->getDuration(), 2);
    // The break is filled, then the earlier chunk is extended.
    [$earlier, $running] = array_values($active->getChunks());
    $this->assertSame($now - 240, $earlier->getEnd());
    $this->assertSame($now - 240, $running->getStart());
    $this->assertEqualsWithDelta($now - 600, $earlier->getStart(), 2);

    $this->assertSame($id, $this->getRepository()->stop()->getId());
    $this->assertNull($this->getRepository()->getActive());
    $this->assertSame($now - 240, $this->getRepository()->slot($id)->getChunks()[0]->getEnd());
  }

  /**
   * Tests stopping an entry whose running chunk started before a finished one.
   */
  public function testStopOverlappingChunks(): void {
    $now = time();
    $id = $this->addSlot(5, $now - 300, 60);
    $this->getRepository()->start(5, 'connector.jira', '', $id);
    $this->getRepository()->setChunkStart($this->getRepository()->slot($id)->lastChunk()->getId(), $now - 600);
    $this->assertTrue($this->getRepository()->slot($id)->isOpen());
    $this->getRepository()->stop();
    $this->assertNull($this->getRepository()->getActive());
    $this->assertEqualsWithDelta(660, $this->getRepository()->slot($id)->getDuration(), 2);
  }

  /**
   * Tests that an entry needs a comment again once its comment is removed.
   */
  public function testRemoveComment(): void {
    $id = $this->addSlot(5, time() - 600, 600, 'Oops');
    $this->open();
    $this->assertCount(0, $this->getRepository()->review('19780101', TRUE));
    $this->type('e');
    $this->app->handle(CharKeyEvent::new('u', KeyModifiers::CONTROL));
    $this->press(KeyCode::Enter);
    $this->assertNull($this->getRepository()->slot($id)->getComment());
    $this->assertCount(1, $this->getRepository()->review('19780101', TRUE));
  }

  /**
   * Tests the enter key stops, switches and resumes.
   */
  public function testEnter(): void {
    $other = $this->addSlot(5, time() - 1, 1);
    $running = $this->addSlot(6, time() - 600, NULL);
    $this->open();
    $this->assertStringContainsString('enter stop', $this->screen());
    $this->press(KeyCode::Up);
    $this->assertStringContainsString('enter switch', $this->screen());
    $this->press(KeyCode::Enter);
    $this->assertSame($other, $this->getRepository()->getActive()->getId());
    $this->press(KeyCode::Enter);
    $this->assertNull($this->getRepository()->getActive());
    $this->assertStringContainsString('enter resume', $this->screen());

    // Space stops the timer whatever is highlighted.
    $this->app->selected = $running;
    $this->press(KeyCode::Enter);
    $this->app->selected = $other;
    $this->type(' ');
    $this->assertNull($this->getRepository()->getActive());
  }

  /**
   * Tests entries stay in the order they were entered.
   */
  public function testOrder(): void {
    $first = $this->addSlot(5, time() - 1, 1);
    $second = $this->addSlot(6, time() - 1, 1);
    $this->open();
    $this->assertSame([$first, $second], array_keys($this->app->sheet->entries()));
    $this->assertSame($second, $this->app->selected);

    // Resuming one doesn't move it.
    $this->press(KeyCode::Up);
    $this->press(KeyCode::Enter);
    $this->assertSame($first, $this->getRepository()->getActive()->getId());
    $this->assertSame([$first, $second], array_keys($this->app->sheet->entries()));

    // The running one is highlighted to begin with.
    $this->open();
    $this->assertSame($first, $this->app->selected);
  }

  /**
   * Tests starting a timer from the row after the last entry.
   */
  public function testNewRow(): void {
    $id = $this->addSlot(5, time() - 600, 600);
    $this->open();
    $this->assertStringContainsString('+ New timer', $this->screen());
    $this->press(KeyCode::Down);
    $this->press(KeyCode::Down);
    $this->assertSame(App::NEW_ROW, $this->app->selected);
    $this->assertStringContainsString('enter new timer', $this->screen());

    // There is nothing to change here.
    foreach (['c', 'e', 'd'] as $key) {
      $this->type($key);
      $this->assertSame(Mode::Home, $this->app->mode);
      $this->assertSame('Highlight an entry first.', $this->app->message);
    }

    // Cancelling comes back to the same place.
    $this->press(KeyCode::Enter);
    $this->assertSame(Mode::Start, $this->app->mode);
    $this->assertFalse($this->app->adding);
    $this->press(KeyCode::Esc);
    $this->assertSame(App::NEW_ROW, $this->app->selected);
    $this->press(KeyCode::Up);
    $this->assertSame($id, $this->app->selected);

    $this->press(KeyCode::Down);
    $this->press(KeyCode::Enter);
    $this->type('abc-12');
    $this->press(KeyCode::Enter);
    $active = $this->getRepository()->getActive();
    $this->assertSame(12, $active->getTicketId());
    $this->assertSame($active->getId(), $this->app->selected);
  }

  /**
   * Tests the new row can be reached when the entries don't all fit.
   */
  public function testNewRowScrolls(): void {
    for ($i = 1; $i <= 40; $i++) {
      $this->addSlot($i, time() - 60 * $i, 30);
    }
    $this->open(80, 24);
    // It opens at the newest entry.
    $this->assertStringContainsString('+ New timer', $this->screen());
    for ($i = 0; $i < 40; $i++) {
      $this->press(KeyCode::Up);
    }
    $screen = $this->screen();
    $this->assertStringContainsString('ABC-1 ', $screen);
    $this->assertStringNotContainsString('+ New timer', $screen);
    for ($i = 0; $i < 40; $i++) {
      $this->press(KeyCode::Down);
    }
    $screen = $this->screen();
    $this->assertStringContainsString('+ New timer', $screen);
    $this->assertStringContainsString('ABC-40', $screen);
    $this->assertStringContainsString('q quit', $screen);
  }

  /**
   * Tests stopping every timer, whatever is highlighted.
   */
  public function testStop(): void {
    $other = $this->addSlot(5, time() - 1, 1);
    $this->addSlot(6, time() - 600, NULL);
    $this->addSlot(7, time() - 600, NULL);
    $this->open();
    $this->app->selected = $other;
    $this->assertStringContainsString('s stop', $this->screen());
    $this->type('s');
    $this->assertNull($this->getRepository()->getActive());
    $this->assertSame(Mode::Home, $this->app->mode);
    $this->assertStringNotContainsString('s stop', $this->screen());

    // Unlike space, it never starts one.
    $this->type('s');
    $this->assertNull($this->getRepository()->getActive());
    $this->assertSame('There is no timer running.', $this->app->message);
    $this->assertSame([], $this->sent);
  }

  /**
   * Tests quitting and sending are listed however narrow the window is.
   */
  public function testFooterFits(): void {
    $this->addSlot(5, time() - 600, NULL);
    foreach ([80, 90, 100, 110, 120, 140] as $width) {
      $this->open($width, 24);
      foreach ([$this->app->selected, App::NEW_ROW] as $selected) {
        $this->app->selected = $selected;
        $screen = $this->screen();
        $this->assertStringContainsString('ctrl+s send', $screen);
        // Quit is against the right hand margin.
        $this->assertMatchesRegularExpression('/  \? help  q quit ?$/m', $screen);
        $footer = current(preg_grep('/q quit/', explode("\n", $screen)));
        $this->assertSame($width - 1, mb_strwidth(rtrim($footer)));
      }
    }
  }

  /**
   * Tests adding time leaves the running timer alone.
   */
  public function testAdd(): void {
    $running = $this->addSlot(5, time() - 30, NULL);
    $this->open();
    $this->type('aabc-12');
    $this->press(KeyCode::Enter);
    $this->assertSame(Mode::Start, $this->app->mode);
    $this->assertSame(2, $this->app->startField);
    $this->assertStringContainsString('Enter how long it took', $this->screen());
    $this->type('1m');
    $this->press(KeyCode::Enter);
    $this->assertSame($running, $this->getRepository()->getActive()->getId());
    $slot = $this->getRepository()->slot($this->app->selected);
    $this->assertSame(12, $slot->getTicketId());
    $this->assertSame(60, $slot->getDuration());
    $this->assertFalse($slot->isOpen());
    $this->assertStringContainsString('Added 1m', $this->app->message);
  }

  /**
   * Tests changing the comment and time together.
   */
  public function testEditBoth(): void {
    $id = $this->addSlot(5, time() - 600, 600);
    $this->open();
    $this->type('eFixed it');
    $this->press(KeyCode::Tab);
    $this->assertSame(1, $this->app->editField);
    $this->type('25h');
    $this->press(KeyCode::Enter);
    // Nothing is saved if either is wrong.
    $this->assertSame(Mode::Edit, $this->app->mode);
    $this->assertSame('', (string) $this->getRepository()->slot($id)->getComment());
    $this->app->handle(CharKeyEvent::new('u', KeyModifiers::CONTROL));
    $this->type('+5m');
    $this->assertStringContainsString('10m → 15m', $this->screen());
    $this->press(KeyCode::Enter);
    $slot = $this->getRepository()->slot($id);
    $this->assertSame(['Fixed it', 900], [$slot->getComment(), $slot->getDuration()]);
    $this->assertStringContainsString('from 10m to 15m. Comment saved.', $this->app->message);

    // The suggestion is only used if it's asked for.
    $other = $this->addSlot(6, time() - 600, 600);
    $this->open();
    $this->type('e');
    $this->press(KeyCode::Enter);
    $this->assertSame('', (string) $this->getRepository()->slot($other)->getComment());
    $this->assertSame('Nothing was changed.', $this->app->message);
  }

  /**
   * Tests filling in the suggested comment.
   */
  public function testCompleteComment(): void {
    $id = $this->addSlot(5, time() - 600, 600);
    $this->open();
    $this->type('c');
    $this->press(KeyCode::Tab);
    $this->type(' and tests');
    $this->press(KeyCode::Enter);
    $this->assertSame(Comment::DEFAULT_COMMENT . ' and tests', $this->getRepository()->slot($id)->getComment());

    // What was typed isn't replaced by something different.
    $this->type('c');
    $this->app->handle(CharKeyEvent::new('u', KeyModifiers::CONTROL));
    $this->type('Other');
    $this->press(KeyCode::Tab);
    $this->assertSame('Other', $this->app->input->value);
  }

  /**
   * Tests running commands.
   */
  public function testCommands(): void {
    $repository = $this->getRepository();
    $repository->addAlias('ABC-7', 'standup');
    $this->open();
    $this->command('start abc-12 1m Fixing 2 things');
    $active = $repository->getActive();
    $this->assertSame([12, 'Fixing 2 things'], [$active->getTicketId(), $active->getComment()]);
    $this->assertEqualsWithDelta(60, $active->getDuration(), 2);

    $this->command('comment Better');
    $this->assertSame('Better', $repository->getActive()->getComment());
    $this->screen();
    $this->command('alias one');
    $this->command('alias two');
    $this->assertSame(['ABC-12', 'ABC-12'], [$repository->loadAlias('one'), $repository->loadAlias('two')]);

    $this->command('add standup 1m Catch up');
    $this->assertSame($active->getId(), $repository->getActive()->getId());
    $this->assertSame(7, $repository->slot($this->app->selected)->getTicketId());
    $this->command('edit 2m');
    $this->assertSame(120, $repository->slot($this->app->selected)->getDuration());
    $this->command('stop');
    $this->assertNull($repository->getActive());

    // Mistakes can be corrected.
    foreach (['nope', 'stop now', 'add standup', 'start abc-404', 'billable soon', 'edit soon', 'alias b@d'] as $line) {
      $this->command($line);
      $this->assertSame(Mode::Command, $this->app->mode, $line);
      $this->assertStringContainsString($this->app->message, $this->screen());
      $this->press(KeyCode::Esc);
    }
    $this->assertNull($repository->getActive());

    // The rest open a dialog.
    $modes = [
      'start' => Mode::Start,
      'add' => Mode::Start,
      'comment' => Mode::Edit,
      'edit' => Mode::Edit,
      'delete' => Mode::Delete,
      'alias' => Mode::Alias,
      'billable month' => Mode::Report,
      'help' => Mode::Help,
    ];
    foreach ($modes as $line => $mode) {
      $this->command($line);
      $this->assertSame($mode, $this->app->mode, $line);
      $this->press(KeyCode::Esc);
      $this->assertSame(Mode::Home, $this->app->mode, $line);
    }
    $this->command('quit');
    $this->assertFalse($this->app->running);
  }

  /**
   * Tests completing commands, and going back to earlier ones.
   */
  public function testCommandCompletion(): void {
    $this->getRepository()->addAlias('ABC-7', 'standup');
    $this->addSlot(5, time() - 600, 600);
    $this->open();
    $this->screen();
    $this->type(':st');
    foreach (['start ', 'stop', 'start '] as $expected) {
      $this->press(KeyCode::Tab);
      $this->assertSame($expected, $this->app->input->value);
    }
    $this->type('stand');
    $this->press(KeyCode::Tab);
    $this->assertSame('start standup ', $this->app->input->value);
    $this->press(KeyCode::Enter);
    $this->assertSame(7, $this->getRepository()->getActive()->getTicketId());

    $this->type(':comment dev');
    $this->press(KeyCode::Tab);
    $this->assertSame('comment ' . Comment::DEFAULT_COMMENT, $this->app->input->value);
    $this->press(KeyCode::Up);
    $this->assertSame('start standup', $this->app->input->value);
    $this->press(KeyCode::Down);
    $this->assertSame('', $this->app->input->value);
  }

  /**
   * Tests telling the time spent apart from the comment.
   */
  public function testSplitEntry(): void {
    $cases = [
      'abc-1' => ['abc-1', '', ''],
      'abc-1 1h 30m Fix' => ['abc-1', '1h 30m', 'Fix'],
      'abc-1 1:30' => ['abc-1', '1:30', ''],
      'abc-1 .5 Fix' => ['abc-1', '.5', 'Fix'],
      'abc-1 2 bugs' => ['abc-1', '', '2 bugs'],
      'abc-1 3message fix' => ['abc-1', '', '3message fix'],
    ];
    foreach ($cases as $text => $expected) {
      $this->assertSame($expected, CommandLine::splitEntry($text));
    }
  }

  /**
   * Tests deleting entries.
   */
  public function testDelete(): void {
    $repository = $this->getRepository();
    $oldest = $this->addSlot(5, time() - 9000, 600);
    $middle = $this->addSlot(6, time() - 6000, 1200, 'Oops');
    $running = $this->addSlot(7, time() - 600, NULL);
    $this->open();
    $this->press(KeyCode::Up);

    // Nothing is deleted without a clear yes.
    $this->type('d');
    $this->assertStringContainsString('Oops', $this->screen());
    $this->press(KeyCode::Enter);
    $this->type('dx');
    $this->assertSame(Mode::Delete, $this->app->mode);
    $this->press(KeyCode::Esc);
    $this->type('dn');
    $this->assertSame(Mode::Home, $this->app->mode);
    $this->assertNotNull($repository->slot($middle));

    $this->type('dy');
    $this->assertSame([$oldest, $running], array_keys($this->app->sheet->entries()));
    $this->assertSame('Deleted 20m from ABC-6.', $this->app->message);
    $this->assertSame($running, $this->app->selected);

    // The first one in the list, then the one that's running.
    $this->press(KeyCode::Up);
    $this->type('dy');
    $this->assertSame($running, $this->app->selected);
    $this->type('d');
    $this->assertStringContainsString('timer will stop', $this->screen());
    $this->type('y');
    $this->assertNull($repository->getActive());
    $this->assertSame([], $this->app->sheet->entries());
    $this->type('d');
    $this->assertSame(Mode::Home, $this->app->mode);
    $this->screen();
  }

  /**
   * Tests an entry that is sent elsewhere while being deleted is kept.
   */
  public function testDeleteSent(): void {
    $id = $this->addSlot(5, time() - 600, 600, 'Done');
    $this->open();
    $this->type('d');
    $this->getRepository()->storeSlot($id, 99);
    $this->type('y');
    $this->assertTrue($this->app->isError);
    $this->assertNotNull($this->getRepository()->slot($id));
    $this->press(KeyCode::Esc);
    $this->type('d');
    $this->assertSame(Mode::Home, $this->app->mode);
    $this->assertStringContainsString('already sent', $this->app->message);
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
    $this->alias('foo');
    $this->press(KeyCode::Enter);
    $this->assertSame('ABC-5', $repository->loadAlias('foo'));

    // Rename.
    $this->alias('d');
    $this->press(KeyCode::Enter);
    $this->assertFalse($repository->loadAlias('foo'));
    $this->assertSame('ABC-5', $repository->loadAlias('food'));

    // Taking another ticket's alias has to be confirmed.
    $this->alias(' taken');
    $this->press(KeyCode::Enter);
    $this->assertStringContainsString('already ABC-7', $this->app->message);
    $this->assertSame('ABC-7', $repository->loadAlias('taken'));
    $this->press(KeyCode::Enter);
    $this->assertSame('ABC-5', $repository->loadAlias('taken'));
    $this->assertSame('ABC-5', $repository->loadAlias('food'));

    // Invalid.
    $this->alias(' b@d');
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
   * Runs a command.
   */
  protected function command(string $line): void {
    $this->type(':' . $line);
    $this->press(KeyCode::Enter);
  }

  /**
   * Types in the alias dialog for the highlighted entry.
   */
  protected function alias(string $text): void {
    $this->command('alias');
    $this->type($text);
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
