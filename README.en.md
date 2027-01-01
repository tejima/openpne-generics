# OpenPNE Generics

[日本語](README.md)

**A social network of your own, for one sentence to an AI.**

OpenPNE Generics is open source for clubs, neighbourhoods and circles of friends that want their own network. Diaries and groups come together with chat, pages everyone writes, maps, forms and tickets, and an AI installs it, shapes it and looks after it.

<sub>Under development. Not an official OpenPNE Project release.</sub>

<p align="center"><a href="#install"><img src="docs/images/intro.webp" width="100%" alt="Introduction video (in Japanese): one sentence turns into a company chat, a festival guide, a venue map, and a form with ticket check-in"></a></p>

<p align="center"><sub>The screens are real; the people and conversations are made up.</sub></p>

<a id="install"></a>

<h1 align="center">"Hey AI, install<br>github.com/tejima/openpne-generics"</h1>

Give this to an AI that works on your computer, such as Claude Code or Codex. The AI that installs it stays on as the manager of your network. You are the **owner**: from here on, you just ask.

```text
Hey AI, install github.com/tejima/openpne-generics
```

**Contents**: [What to ask next](#ask) · [What it can become](#places) · [What is inside](#apps) · [The network underneath](#sns) · [Send us how you use it](#join)

<a id="ask"></a>

## What to ask next

There are no settings to learn. Starting it, growing it, opening it to people and looking after them: you ask an AI, every time.

1. **Leave the setup to an AI.** Ask an AI that works on your computer, such as Claude Code or Codex. It gets what is needed, starts the network, makes your account and tells you how to log in.
2. **The AI that installed it stays as the manager.** When you first log in, a topic in the manager's room is waiting for you, asking what kind of network you want. Only the built-in features, such as diaries and groups, are there at first; the other apps appear as you need them. (It speaks Japanese for now.)
3. **Ask for the place you want.** Send the manager a message on the network: "Call it Weekend Campers", "Make it forest green", "Start a group for people who like photos". For bigger changes to the look or the features, ask the AI that installed it, and it changes the program itself.
4. **Ask it to look after your members.** The manager answers their questions and brings their requests to you; you reply "OK". The AI can also look for unwanted posts and propose deleting them. Nothing is deleted until you decide.

<p align="center">
  <img src="docs/images/apps/manager-before.webp" width="30%" alt="Home before asking: named OpenPNE, blue">
  <img src="docs/images/apps/manager-talk.webp" width="30%" alt="Asking the manager in the topic of its room, and its answer">
  <img src="docs/images/apps/manager-after.webp" width="30%" alt="Home after asking: renamed, green">
</p>

Each request makes it more your own. It starts on your own computer; when you want to invite people, ask the AI how to publish it.

Step-by-step examples: [tutorial](docs/tutorial/1-talk.md) (in Japanese).

**Try the chapter of the day.** Every day we play the owner of a different made-up community, and build what was missing. Each feature is a branch: [day1](https://github.com/tejima/openpne-generics/tree/day1), a secret society's rooms that outsiders cannot even see (already in the main version), [day2](https://github.com/tejima/openpne-generics/tree/day2), an apartment block's circulars that show who has not read them yet, [day3](https://github.com/tejima/openpne-generics/tree/day3), a well-building NPO that pastes its leaflet, and its AI manager turns it into a site in conversation, introducing and adding one thing at a time, [day4](https://github.com/tejima/openpne-generics/tree/day4), a software company whose AI calls everyone at 11 and draws lots for who lunches with whom (now in the main version), and [day5](https://github.com/tejima/openpne-generics/tree/day5), a class reunion 35 years on, with a seating plan under everyone's school-day names, where an empty seat is someone still to be found. Ask for "openpne-generics, the day3 branch", or tell the AI that installed your site "I want to try day3". A chapter stays as it was on the day it came out; only those we know are in use get later fixes, so choose the main version for a site you open to others. [Tell us if you use one](https://github.com/tejima/openpne-generics/issues/new?template=0-use.yml). (In Japanese.)

<a id="places"></a>

## It always starts with the same phrase

### 1. "Our work chat costs too much"

> **You:** Hey AI, install github.com/tejima/openpne-generics
>
> **AI:** It's in. What kind of place shall we make it?
>
> **You:** Our work chat is expensive. Chat is all we need.
>
> **AI:** Then **Flow** is for you. I hid the rest, and set your company's name and colour. Here you go.

<p align="center"><img src="docs/images/apps/case1.webp" width="85%" alt="A company chat about today's deliveries"></p>

### 2. "We need a guide for the people coming to our event"

> **You:** Hey AI, install github.com/tejima/openpne-generics
>
> **AI:** It's in. What kind of place shall we make it?
>
> **You:** I want a guide for everyone taking part in our fair. How should I do it?
>
> **AI:** **Stock** fits: keep the information there, and everyone can read it and improve it. Here you go.

<p align="center"><img src="docs/images/apps/case2.webp" width="85%" alt="A page about loading in for a fair"></p>

### 3. "Words are not enough to talk about the venue"

> **You:** Hey AI, install github.com/tejima/openpne-generics
>
> **AI:** It's in. What kind of place shall we make it?
>
> **You:** We are planning a summer festival. I say "next to that tree" and everyone looks at a different tree.
>
> **AI:** That calls for **Map**: put notes on the venue plan and talk right there. Here you go.

<p align="center"><img src="docs/images/apps/case3.webp" width="85%" alt="A venue plan with replies to a note"></p>

### 4. "Sign-ups and the door, together"

> **You:** Hey AI, install github.com/tejima/openpne-generics
>
> **AI:** It's in. What kind of place shall we make it?
>
> **You:** We are holding a workshop. I want to ask what people prefer, and check them in on the day.
>
> **AI:** **Form** to ask, **Ticket** for the door: answers as charts, entry by QR code. Here you go.

<p align="center"><img src="docs/images/apps/case4.webp" width="85%" alt="Charts of the answers to a survey"></p>

<p align="center"><img src="docs/images/apps/four-places.webp" width="95%" alt="Four places made from the same network, each with its own name and colour"></p>

One phrase, and four places with different names, colours and features. Whatever you need later is one request away.

<p align="center"><sub>The conversations are examples. The people, talk and events are made up.</sub></p>

<a id="apps"></a>

## Generic apps

The features people know from well-known apps, rebuilt as open source (those apps themselves are not included).

- **Simple and easy to use.** The features used often; special ones are left out
- **Each app does what it is good at.** Flow is for talking now; what should last goes to Stock
- **Light.** They run on the network's own server, with no server for each app
- **No service fees**, however many members join (you still pay for your server, and payment fees on paid tickets)
- **Ten times the value, connected to the network.** They use its members, groups and social graph as they are: no second account, no inviting everyone again
- **Between communities, too.** We are also working on ways for communities that run OpenPNE to be of more use to each other

Here are the features at work in those four places, one by one. All five are ready as soon as it is installed.

### Flow: talk now

Chat with groups as the channels: reactions, replies, images, search, unread marks. A meeting can appear as a time slot inside the conversation.

<p align="center">
  <img src="docs/images/apps/flow-timeline.webp" width="70%" alt="Flow: channels and members on the left, the talk and a meeting time slot on the right">
  <img src="docs/images/apps/flow-talk.webp" width="23%" alt="Flow on a phone">
</p>

### Stock: keep it

Flow is the talk of the moment; Stock is where what should last is kept. Decisions, how-tos and memories become wiki-style pages that everyone improves, in a visual editor or in wikitext, with tables, contents, history, differences and a watchlist.

Pages are rendered by [Parsoid](https://www.mediawiki.org/wiki/Parsoid), the same engine as in MediaWiki, the software behind Wikipedia. This is open source, and so we gladly build on good open-source libraries.

<p align="center">
  <img src="docs/images/apps/stock-page.webp" width="48%" alt="A Stock page">
  <img src="docs/images/apps/stock-edit.webp" width="48%" alt="The same page in the visual editor">
</p>

### Map: think in places

Pins, lines, areas and sticky notes on OpenStreetMap or on one image, such as a venue plan. Notes take replies and can be marked as resolved.

<p align="center">
  <img src="docs/images/apps/map-note.webp" width="48%" alt="Replies to a sticky note on a venue plan">
  <img src="docs/images/apps/map-osm.webp" width="48%" alt="Pins on OpenStreetMap">
</p>

### Form: ask and sum up

Surveys and sign-ups. Answers turn into charts, and export as CSV.

<p align="center">
  <img src="docs/images/apps/form-results.webp" width="70%" alt="Charts of the answers">
  <img src="docs/images/apps/form-answer.webp" width="23%" alt="Answering on a phone">
</p>

### Ticket: get people to come

Event tickets with a QR code and a number, which can be passed to another member and checked in at the door. Free tickets work as is; paid ones need a contract with [PAY.JP](https://pay.jp/).

<p align="center">
  <img src="docs/images/apps/ticket-event.webp" width="30%" alt="Choosing tickets">
  <img src="docs/images/apps/ticket-mine.webp" width="30%" alt="My tickets, with a QR code">
</p>

<a id="sns"></a>

## The network underneath

Every one of them has diaries, groups, messages and friends, so the ties between people stay.

<p align="center">
  <img src="docs/images/en/home.webp" width="30%" alt="Home">
  <img src="docs/images/en/talk.webp" width="30%" alt="A group talk">
  <img src="docs/images/en/entry.webp" width="30%" alt="A diary entry">
</p>

It is built on [OpenPNE 4](https://github.com/openpne/openpne), an open-source social network. **It follows OpenPNE's latest development**: while in development, it takes in the changes on upstream's [`main`](https://github.com/openpne/openpne/commits/main) regularly instead of waiting for stable releases.

> **Under development.** There are no releases yet, and behaviour and stored data change without notice. The added screens are mostly in Japanese only.
>
> **Not an official OpenPNE Project release.** Bring questions and bugs to this repository's [issues](https://github.com/tejima/openpne-generics/issues).
>
> [Installing by hand and settings](docs/getting-started.ja.md) (in Japanese) · [Contributing](CONTRIBUTING.md) · [Reporting a vulnerability](SECURITY.md) · [Apache License 2.0](LICENSE) ([NOTICE](NOTICE))

<a id="join"></a>

## Send us how you use it

What helps most is a real example: what kind of group you are, what you needed, the words you gave your AI, and how it turned out, with pictures or a video. AI can write the code; only you know the need. [How to send it](CONTRIBUTING.md) (in Japanese; English is welcome).
