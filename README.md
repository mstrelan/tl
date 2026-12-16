![Build status](https://travis-ci.org/larowlan/tl.svg?branch=master)
## Command line time-logger

* Entries stored in sqlite in your home directory
* Sends complete entries to redmine or jira, or both at the same time

## Requirements

* PHP 8.1+
* php8.1-sqlite3
* php8.1-pdo_sqlite


## Installation

### Linux or homebrew w/ wget

```bash
# Get the phar
wget http://larowlan.github.io/tl/tl.phar
```

### OSX

```bash
# Get the phar
curl -O https://github.com/larowlan/tl/raw/master/tl.phar
```

## Setup

```bash
# Copy to /usr/local/bin/ or somewhere else in your $PATH
sudo cp tl.phar /usr/local/bin/tl
# Set execute flag
sudo chmod 775 /usr/local/bin/tl
```

## Setup the db

```bash
tl install
```

## Configure your redmine details

```bash
tl configure
# follow the prompts
```

## Updating

```bash
tl self-update
```

## Interactive screen

```bash
tl ui
```

Track your whole day from one screen: see the running timer and today's entries,
start and stop timers, add comments, and send everything when you're done.

Entries show the exact time and what it rounds to, e.g. `1h 10m → 1h 15m`.
Today's total adds up the rounded times, to match what gets sent.

| Key      | Action                                                             |
|----------|--------------------------------------------------------------------|
| `n`      | Start a timer. Type an alias, ticket number or words to search for |
| `a`      | Add time to a ticket without starting a timer                      |
| `enter`  | Start or stop the highlighted entry, or begin one on the last row  |
| `s`      | Stop the timer, whatever is highlighted                            |
| `space`  | Stop the timer, or resume the highlighted entry                    |
| `e`      | Change its comment or time, e.g. `1h30m`, `1:30`, `+15m` or `-15m` |
| `d`      | Delete it, after checking with you. Sent entries can't be deleted  |
| `ctrl+s` | Finish up: recap, fill in missing comments, check it, then send    |
| `b`      | Billable report by project: day, week, month and so on             |
| `:`      | Type a command                                                     |
| `?`      | Help                                                               |
| `q`      | Quit. The timer keeps running                                      |

When entering a time, a number on its own is hours, so `2` is 2 hours. After a `+`
or `-` a whole number is minutes, so `+15` adds 15 minutes.

When starting a timer or adding time, `tab` moves between the ticket, an
optional comment and the time you've already spent, e.g. `45m`. Filling in
either of those begins a new entry. Added time ends now, and needs the time
spent. `ctrl+t` lists tickets assigned to you and `ctrl+n` sets an alias.

When editing, `tab` fills in the suggested comment so that you can change it, or
moves between the fields if there isn't one. `↑` and `↓` always move between them.

Press `:` for commands. `tab` completes commands, tickets and comments, and `↑`
goes back through earlier commands.

```
start abc-12 45m Fixing the header
add standup 15m Daily catch up
stop
comment Fixed the footer too
edit +15m
alias header
billable month
```

`comment`, `edit`, `delete` and `alias` apply to the highlighted entry. Without
anything after them, commands open the matching dialog.

## Usage

Assuming you have two tickets number 3546 and 4791.
```bash
# start work on 3546
tl start 3546
# stop work
tl stop
# continue work
tl start 3546
# stop working on 3546, work on 4791
tl start 4791
# see how long on open ticket
tl open
# stop work
tl stop
# see total unsent
tl total
# edit entry
tl edit [slot id] [hours]
# add a new entry
tl add 3546 [hours]
# review entries
tl review
# comment on entries before sending
tl comment
# delete entry before sending
tl del 3546
# send entries to redmine
tl send
# show all available commands
tl list
# show help for any command
tl help [command]
```
Rinse and repeat the next day

## Docker

### Installation

**Build this image**

```bash
docker build -t larowlan/tl .
```

NOTE: Until we have builds on the Docker Hub.

**Bash alias**

The following will make your `tl` cli command appear like it's running native, but it's not! it's running in
a container!

Add the following to your `~/.bashrc` file.

```bash
alias tl='docker run -v $HOME:/root -it --rm larowlan/tl'
```

**Run**

You can now follow the same steps as above for installation.

eg.

```bash
tl install
```
