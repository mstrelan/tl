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

| Key     | Action                                                             |
|---------|--------------------------------------------------------------------|
| `n`     | Start a timer. Type an alias, ticket number or words to search for |
| `space` | Stop the timer, or resume the highlighted entry                    |
| `enter` | Switch the timer to the highlighted entry                          |
| `c`     | Comment on the highlighted entry                                   |
| `e`     | Change its time, e.g. `1h30m`, `1:30`, `+15m` or `-15m`            |
| `a`     | Give the ticket an alias, or change it                             |
| `s`     | Finish up: fill in missing comments, check it, then send           |
| `b`     | Billable report by project: day, week, month and so on             |
| `?`     | Help                                                               |
| `q`     | Quit. The timer keeps running                                      |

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
