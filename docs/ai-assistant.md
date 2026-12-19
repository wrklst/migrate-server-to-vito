# Working with an AI assistant

The tool was built to be operated by an AI coding assistant together with the person responsible, and that is how
we use it. A migration is a clear scenario: a known inventory, a plan of small steps, a defined end. What makes it
tedious for a person is the number of steps, and what makes it risky is the surprise in the middle. An assistant is
good at the first and, with the code of the tool in front of it, useful for the second.

## The setup

Open the checkout in an environment where the assistant has a terminal in the project: Herd Studio, Claude Code,
or another agent that reads `AGENTS.md`. In Herd Studio the web interface is in the preview next to the
conversation, so you see the plan change while the assistant works.

[`AGENTS.md`](../AGENTS.md) tells the assistant how to operate the tool and what it must not do on its own. Notes
about your own installation (which servers are done, what you decided, what was learned) belong into
`AGENTS.local.md`, which git ignores.

## What the assistant does

- reads the state (`migrator:status`, `migrator:plan --next`) and tells you where things are,
- runs the steps that only read or that you asked for, and runs waiting steps again until they are through,
- shows you the commands of steps that are done by hand,
- reports what stops a site or server, with the detail from the setup audit.

## What stays with you

- **Every destructive step.** Rebuilding a server, removing it from its panel, deleting an old copy or a volume, taking
  sites offline: the assistant needs your yes for that exact step on that exact server or site, in the conversation. "Go
  ahead with the migration" is not that.
- **Switching DNS.** Only for the site you asked to go live.
- **Taking setup on by hand.** That is a promise that a person recreates something; an assistant cannot make it for
  you.
- **Tokens.** Enter them on the Settings page, not into the chat.

## When something blocks

This is where working in concert pays off. A step stops because a site uses something the tool does not carry over,
or a provider answers differently than expected. The assistant can read the code that stopped, look at what the
provider actually returns, add support for the case together with a test, and run the step again. The alternative,
ticking a stopped step off by hand, is exactly what the tool is built to prevent.

Things that happened to us and were solved this way: a rebuilt server that accepted no key (now handled through the
Hetzner rescue system), a site whose page cache rules had to be recreated in Nginx, applications whose database
SpinupWP does not report (now found in their configuration), an API that had moved additional domains to another
endpoint.

Ask the assistant to say what it verified and what it only derived. Code that was never run against a real server
is worth knowing about before it meets one; the rehearsal backup of the offline strategy exists for that reason.
