# For AI agents

OpenPNE is a community site built with Laravel. Members' pages come in two looks: Modern (React,
`resources/js`) and Classic (Blade, `resources/views`). The admin panel is React as well
(`app/Admin`, `resources/js/admin`).

https://www.openpne.jp/agents.md leads to this file as it is in the newest release. The links are
relative to where it leads.

If you were asked to work on a site and do not run on its server, ask how you can reach it.

- **Asked to install this** (「インストールして」「動かして」), without a server being named: follow
  [.agents/skills/openpne-local/SKILL.md](.agents/skills/openpne-local/SKILL.md). It sets the site up on the
  person's own computer with one command, and you stay on as its community manager. To change how the
  site looks or works afterwards, follow
  [.agents/skills/openpne-customize/SKILL.md](.agents/skills/openpne-customize/SKILL.md).
- **Asked for a chapter** (「day2 をインストールして」「day2 を試したい」): the branches `day1`, `day2`, … each add one
  feature on top of `main` as it was that day; most get no later fixes. For a new site clone with `-b day2`, then install as above; for a site that already runs,
  follow 「章を試す」 in [.agents/skills/openpne-support/SKILL.md](.agents/skills/openpne-support/SKILL.md).
- **Looking after a site installed that way** (「更新して」「控えを取って」「開かない」): follow
  [.agents/skills/openpne-support/SKILL.md](.agents/skills/openpne-support/SKILL.md).
- **Opening such a site to the internet** (「公開して」「スマホで見たい」), through Cloudflare Tunnel: follow
  [.agents/skills/openpne-publish/SKILL.md](.agents/skills/openpne-publish/SKILL.md). Never do it before the
  owner has said yes to what its check found.
- **Asked to share how this site is used, or to report a bug** (「この使い方を送って」「不具合を知らせて」): follow
  [.agents/skills/openpne-contribute/SKILL.md](.agents/skills/openpne-contribute/SKILL.md). Reproduce a bug first, show the
  owner everything, and let the owner press the button that sends it. A vulnerability never goes into a public issue.
- **Asked for something the site does not do yet** (「貸し借りできる場所がほしい」「当番表を作って」「〇〇みたいなアプリを
  入れて」): follow [.agents/skills/openpne-app/SKILL.md](.agents/skills/openpne-app/SKILL.md) before designing or
  writing anything. Four rules hold for every app added to this site:
  1. **Its screens are its own.** Do not blend them into the social network. Model them on the service people already
     use for that purpose; the only shared piece is the icon at the top left that leads back.
  2. **People come from the social graph.** Names, photos, groups, friends and blocks are always read from the site,
     never registered again inside the app.
  3. **Links go both ways.** Every item has a URL that becomes a card in diaries and Flow, is listed on its owner's
     profile and its group's page, and shows what was said about it.
  4. **Privacy settings always hold.** An app never shows anything to someone who could not see it on the site itself:
     profile fields, age, diaries, friends-only posts, groups and blocks, in lists, counts, cards, notifications and
     search alike. This one has no exceptions, not for the owner's request, an administrator or an AI.
- **Updating a site to a newer release**: follow
  [.agents/skills/updating-openpne/SKILL.md](.agents/skills/updating-openpne/SKILL.md).
- **Changing the source of a site**: read [docs/changing-the-source.md](docs/changing-the-source.md)
  first, and record the change as it says. The next update depends on that record.
- **On a server that holds members' data**, or other people's: what you read there goes to the
  company that runs your model, if one does. Tell the person before you start, and let them choose
  whether you work there or [without seeing the data](docs/ai-help-steps.md).
- **Installing**: follow [docs/installing-with-an-agent.md](docs/installing-with-an-agent.md).
- **Developing**: [docs/developing.md](docs/developing.md). How each part works is in
  `docs/internals/`; read the one for the part you change.
