# Help pages

These Markdown files are the user guide. The site shows them under **Help** (`/help`), and
they read the same here on GitHub.

Each file starts with a header that says who may see it:

```
---
title: Sharing files
audience: staff
section: sharing
order: 10
summary: One line shown in the help index.
---
```

- `audience`: `public` (anyone, also without an account), `guest`, `staff` or `admin`.
  People see their own level and the levels below it, so admins see everything.
- `section`: `outside`, `basics`, `files`, `sharing` or `admin`, which are the groups on the
  help index.
- `order`: the position within the section, lowest first.

Files without this header, such as this README, are not shown on the site.

The site renders a safe subset of Markdown:
- headings, paragraphs, lists, tables, code, block quotes (shown as notes), and bold and
  italic text
- links to other help pages, written as `[text](other-page.md)`
- https links
- images from `img/`, written as `![description](img/name.svg)`. Use SVG drawings with a
  white background, so they show the same on GitHub, on the site, and in dark mode.

Raw HTML is never passed through. The command-line guide is in [../cli/](../cli/README.md)
and is not shown on the site.
