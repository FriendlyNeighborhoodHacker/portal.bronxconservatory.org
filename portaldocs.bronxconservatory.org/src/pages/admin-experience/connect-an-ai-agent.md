---
layout: ../../layouts/DocsLayout.astro
title: Connect an AI Agent
description: Letting an AI assistant such as Claude work in the portal as you, through an API token.
---

# Connect an AI Agent

An admin can let an AI assistant, such as Claude, work in the portal on
their behalf: look up a student, find an open slot, record a check, add a
note to a lead. The assistant connects with an **API token** that you make
yourself.

## What a token is

A token is a long password for a program. Whatever holds it acts **as you**:

- It can see and do what you can, and nothing more.
- Everything it does is recorded in the activity log under **your name**,
  marked as done through an agent, with the name of the token it used.
- You can switch it off at any moment.

There are no separate "bot" accounts. Every action in the portal is always
some real person's action.

## Make a token

1. Open **My Profile** (your photo, top right) and choose **API Access**.
2. Say what it is for ("Claude connector").
3. Choose what it may do:
   - **Read only** (the starting choice): it can look, and change nothing.
     A good way to begin.
   - **Full access**: everything you can do yourself.
   - Tick the box under those to let a read-only token also run read-only
     database queries, which helps while data is being checked.
4. Choose how the program will be given it:
   - **Connector token** for Claude on the web, on a phone, or in the
     desktop app's Connectors screen. You get one web address to paste.
     It always expires (30 days unless you choose otherwise, 90 at most).
   - **Header token** for a program that can send a header, such as Claude
     Code. The page gives you the command to run. It can last up to a year, or
     until you revoke it.
5. Press **Make token**. The page shows the token **once**. Copy it then;
   it cannot be shown again.

## Add it to Claude

1. In Claude, open **Settings**, find **Connectors**, and add a custom
   connector. (Claude's menus change from time to time; look for adding a
   custom connector or a remote MCP server.)
2. Paste the address the portal showed you as the connector's address. It
   needs no other sign-in.
3. Start a new conversation and ask it something simple first: "Which
   semester is current in the BCM portal?"

If the portal says connector tokens are not accepted on this site, a
developer has to switch them on first.

Treat that address as a password. Anyone who has it can act as you until it
expires or you revoke it. Do not put it in an email or a shared document.

## What the assistant will and will not do

- **It asks before money moves.** Anything that posts to a family's ledger
  (confirming a reservation, a payment, a scholarship) is shown to you line
  by line first, and only goes ahead with the total you saw. If the figures
  have changed in the meantime, it stops and shows you again.
- **It cannot charge a card.** It can record a check or cash you received,
  exactly as the Record Payment button does.
- **It tells you before sending email.** Only a few actions email anyone
  (an account invite, a password reset). Scheduling, cancelling and
  converting a lead send nothing, as on the site.
- **It cannot make tokens, set passwords, or see the server logs.**
- **A cancelled lesson stays cancelled.** As on the site, there is no
  un-cancel; the assistant books a one-off lesson in its place if needed.

The portal holds families' and children's details, and an assistant reads
them on the service that runs it. Give it no more access than the job needs,
and prefer a read-only token for looking things up.

## Renew or revoke

On **API Access**, each of your tokens has two buttons:

- **Renew** makes a new token to replace one that is about to expire. The
  old one stops working at once; paste the new address into Claude.
- **Revoke** switches a token off for good. Whatever was using it stops on
  its next request.

If you ever think a token has been seen by someone else, revoke it and make
another. It costs nothing.

## Seeing what it did

Developers can open **Admin > Maintenance > Activity Log** and choose
**Done through: MCP** to see everything done by agents, each entry with the
person it acted as and the token it used. **Admin > Maintenance > API Tokens**
lists every token on the site and can revoke any of them.

## For programmers

The same operations are available to programs as a JSON API under `/api/`,
using a header token. The endpoints, scopes, and rules are in
`docs/api-spec.md` in the repository.
