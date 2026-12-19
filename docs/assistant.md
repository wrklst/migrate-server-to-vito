# The assistant in the browser

The **Assistant** page drives a coding agent on this machine, with your own login, in this project: today
[Claude Code](https://claude.com/claude-code). It is the same program as in a terminal or in Herd Studio, and it is
driven the same way, through JSON lines on its input and output (`--input-format stream-json --output-format
stream-json`). Every permission prompt it would show in a terminal comes to the page instead
(`--permission-prompt-tool stdio`): allow once, allow for this conversation (kept for the session only, never written
into the project's settings), or decline.

- **Ask every time** or **Auto, ask before risky**, per conversation, switched at any time in the message box. In
  auto mode the page answers Claude Code's permission prompts itself and allows what is not risky; deleting, DNS,
  pushing, deploying, stopping services, migration steps, `--force`/`--confirm`, files outside the project and
  `.env` still come to you, with the reason (`App\Services\Assistant\Risk`). Claude Code's own `auto` mode is not
  used: in a test it let `sudo rm -rf` on a production server through without asking.
- "Allow for this conversation" holds for every later turn of it, not only the current one.
- The page always shows which program, which version and which model answer, like
  `Claude Code 2.1.347 · claude-opus-5-5`. A new conversation can choose a model.
- Each message starts a runner in the background (`php artisan assistant:run <id>`) that holds the program for one
  turn and writes what happens into the database; the page reads it from there every second. The next message
  continues the same session (`--resume`). Stop interrupts a turn.
- The program reads `CLAUDE.md`/`AGENTS.md` of the project and is told it runs in the browser, in which mode the tool
  is, and that the rules of `AGENTS.md` on what needs your word hold here too.
- The runner gives it a login shell's `PATH`, `HOME` and the SSH agent, so `ssh`, `git` and `php` work in its
  commands. Its log is `storage/logs/assistant-<id>.log`.

## Settings

In `.env`, all optional:

| Variable | Default |
| --- | --- |
| `ASSISTANT_CLIENT` | `claude` |
| `ASSISTANT_CLAUDE_BINARY` | found in `~/.local/bin`, `/opt/homebrew/bin`, `/usr/local/bin` |
| `ASSISTANT_CLAUDE_MODEL` | Claude Code's own default |
| `ASSISTANT_PHP` | Herd's command line PHP |
| `ASSISTANT_TURN_TIMEOUT` | 60 (minutes) |

## Another client, like Codex

Everything specific to Claude Code is in `App\Services\Assistant\ClaudeCode`, behind the interface
`App\Services\Assistant\AssistantClient`: its arguments, its protocol, how its permission prompts are read and
answered, how a turn is interrupted, which models it offers. The runner and the page only see neutral events (text,
tool call, tool result, permission prompt, result). Another client implements the same interface and is registered
in `config/assistant.php` under `clients`; `ASSISTANT_CLIENT` chooses it. Codex fits with `codex app-server`, which
speaks JSON-RPC over stdio and sends approval requests for commands and file changes. The test
`another command line client runs through the same interface` shows the smallest possible client.
