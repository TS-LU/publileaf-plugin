# PubliLeaf manual for authors

How to turn your finished book file into a catalogue entry with a reading sample. No technical knowledge needed. Applies to version `1.4.0`.

**Most important first:** everything you upload stays private. Only what is explicitly approved becomes public.

## Before you start

- Your account has the role **PubliLeaf creator** (or administrator). If it manages nothing but books, signing in leads straight to them.
- You have a finished file **without copy protection**, at most 128 MB. Your server may allow less; the limit is shown when you upload.

| File type | Good for | Note |
|---|---|---|
| EPUB 3 | Text books, fixed-layout books and comics | The best choice for a new book. |
| EPUB 2 | Text books from older programs | Not for books with a fixed layout. |
| CBZ | Comics | Pages as JPEG, PNG or WebP, at most 400. |
| PDF | Finished page layouts | On some servers your browser prepares the pages: keep JavaScript on. The pages keep their size and are hard to read on a phone. For a text book, save the manuscript as EPUB 3 instead. |

**EPUB 3 from your program:** in LibreOffice choose **File → Export As → Export as EPUB** and keep version 3.0. Calibre makes EPUB 2 unless you set **EPUB version** to 3 when you convert; PubliLeaf takes both. Pages can export EPUB as well.

Text books may bring their own design. PubliLeaf does not use it for the sample. **Some EPUB files are still rejected**, for example those with scripts, audio, video, formulas, encrypted or obfuscated fonts, or a fixed layout with own fonts or more styling than making one image fill each page. This is not your fault. Your file stays unchanged; send the message to your administrator.

If PubliLeaf says **“Books cannot be uploaded yet”**, the setup is not finished. Ask the person who manages the website.

## Your books

**PubliLeaf** opens with your books. Those that are **Not online yet** come first, each with its four steps, what is still missing and a button for the next step. The **Online** books follow; each says how much of it can be read and, if it is for sale, its price.

Use **All**, **Not online yet** and **Online** to narrow the list, or search by **Title or author**.

A book that readers cannot see can be put away: open the **⋯** button next to it and choose **Archive**. Nothing is deleted: it moves to **Archived**, where **Bring back** returns it. Publishing it, or putting its shop product on sale, brings it back by itself.

Your book files may take a certain amount of space, usually 5 GB. When little of it is left, **My books** says so. Earlier files of a book count too. Delete a book you no longer need, or ask the person who manages the website for more space.

## Delete a book

Open the book under **My books** and choose **Delete this book…** at the end of the page. The next screen lists what will be removed: the draft, every stored file with its samples, covers and marked images, and everything of the book that is online. It cannot be undone, so keep your own copy of the manuscript.

A book that has been ordered in the shop cannot be deleted, because buyers keep their downloads. You can **take it offline** instead: it disappears from the website and is no longer sold. A book that is online can only be deleted by someone who may publish books.

## Publish a book

Four steps lead you through it. Each asks one question. You can stop at any time and continue later. While you enter the details or pick the sample, **Save and continue later** keeps what you entered.

### 1. File: choose the file of your book

1. Open **PubliLeaf** in the WordPress menu and click **Add a book**.
2. Drag your file onto the large field, or click it and choose the file. The upload starts by itself. A bar shows how far it is, and **Cancel upload** stops it. Keep the page open until the next step appears.

PubliLeaf creates your draft from the file and names it after the title in the file, otherwise after the file name. Only you see this file. If it is rejected, no draft is created. Try again with a corrected file.

If the same file already belongs to one of your drafts, as its current edition or first upload, PubliLeaf opens that draft. If you still want a second one, first open **I do not know which file to take** and tick **Create a separate draft even if I already uploaded this file**.

### 2. Details: are these details right?

PubliLeaf reads them from your file. This is exactly what people will see on the website:

- **Title** (required, up to 200 characters)
- **Who is the book by?** (up to 200 characters)
- **What is it about?** (2 or 3 sentences, up to 1000 characters)
- **ISBN** (only if your book has one): the 10 or 13 digits as you got them, with or without hyphens. PubliLeaf checks the last digit and says when the number does not fit. If your book has one ISBN for each format, enter the one of this file.

Your cover picture from the file is shown next to the fields. If the file has none, give the book a cover picture in your writing program, export it again and upload the new file one step back. Click **Save and continue**.

![The step "Details" with the data read from the file](images/details.png)

### 3. Reading sample: what may people read first?

Tap the sections that everyone may read for free. The rest stays private. In text books a section is usually a chapter, in comics and PDF a page, shown with its picture. The title page or imprint can be sections of their own.

A few sections or pages are already ticked as a suggestion. In a text book these are the first sections that have text: about a tenth of the book, at most 2 chapters, plus up to three short pages before them such as the title page. If every section is very short, as in many children’s books, and in picture books, the first pages are suggested as for comics. The suggestion stays in the first half of a book; in a book of fewer than twelve sections it may go up to the sixth. A chapter too long for a sample is passed over, and if most of the text is in such chapters PubliLeaf says so. In comics and PDF they are the first pages: about a tenth of the book, at least three where that is no more than half of it, and at most 12. A section marked **No text**, such as a cover page, has nothing to read in the sample. **Take our suggestion** brings the suggestion back. Click **Save sample and continue**, or **Continue without a sample**. If a sample of an earlier file is online, that button reads **Keep the sample that is online**; to take the sample down, untick it in the last step.

**Look before you tick.** Each section or page has a **Preview**: a small picture, or the first words of a text section. Click it to see it large, move on with **Previous page** and **Next page** (in text books **Previous section** and **Next section**) and tick **Free to read** without leaving the preview. Only people who may edit the book see these previews. For a large PDF your browser may load the whole file first, which takes a moment.

If you tick more than half of the pages of a comic or PDF, PubliLeaf says so; you can still continue.

Limits: at most 12 sections or pages and never the whole book. In text books the sample may be at most 40 % of the text and no larger than 20,000 bytes. Accented and other special characters count more than once, so it is often a little less than 20,000 characters. Text samples keep headings, paragraphs, italics, bold, lists, quotations, tables and pictures, but no links or design. Pictures carry the visible watermark; very small ornaments, GIF images and drawings are left out, as are pictures beyond the twelfth. Italics and bold that the book's stylesheet gives to a simple class are kept too; other styling is not. Whoever buys the book gets your file unchanged. A selected page without text, such as a cover page, is left out. Every section or page of a sample carries a visible mark.

### 4. Publish: all correct?

You see the cover, title, name and description as others will, and **Read the sample** opens the sample. Three ticks decide what becomes visible:

- **Show the book page** (title, your name and the short text)
- **Show the cover** (open the line below it to describe the picture for people who cannot see it)
- **Allow the reading sample**

A part without a tick stays private. Your whole book file is never published.

![The last step with the preview and the three ticks](images/review.png)

- **If you may publish:** click **Publish now**. Then you can open the book on the website.
- **If not:** click **Save for approval**. The people who can approve it get an email and also see in "My books" that a book waits. You get an email when your book is online, or when it was sent back to you. Then the reason stands at the top of every step until you change the book and save it for approval again.

Once approved, your book has its own public page. Catalogue and book cards link to it. Series, language, categories and links to shops are under **More settings**; an administrator can add them, or you if you may publish. Otherwise tell your administrator if you want these shown.

## What your readers see

**Read the sample** opens the reader over the page, with your title and the sample; without JavaScript it is a page of its own, which also has a link **Back to the book** once your book page is online. After the last page the reader says that the sample ends and leads to your book page. There readers can:

- make text larger or smaller, or zoom into page pictures,
- choose the colors **Automatic**, **Light**, **Sepia** or **Dark**,
- tick **Remember my place on this device** and continue there later.

These choices stay in the reader's own browser; nothing about them is sent to the website. A sample that is shown inside a page (embedded reader) has no settings; **Open the full sample reader** leads to them.

Sections are offered with their names from the table of contents; a section without a name is shown as **Section** and its number.

## Change or withdraw a book

Click **Change** next to the book. Remove a tick to take that part back, or go to an earlier step to change the file, details or sample. What is online stays as it is until it is published again with **Save changes**.

If you last used **More settings**, **Change** opens the one-page editor instead. **Continue with the publishing assistant** there brings you back to the steps, and **Change** opens them again from then on.

## Tell readers when your book is out

Your book page can have a form **Notify me** before the book is out. Readers leave their email address and get one message later. The page has to be online for this; the book file can follow.

1. Open **More settings → Message when the book is out**, tick **Offer “Notify me” on the book page** and save. Enter the day the book comes out if you know it.
2. **PubliLeaf → Notifications** shows how many readers wait. You see the numbers, not the addresses.
3. When the book is out, open it there, read the message and send it. If you may not publish yourself, ask your administrator to send it.

## Give away a review copy

Under **PubliLeaf → Review copies and gifts** you make a link for one person, for example a book blogger. It works for the time you choose and for 5 downloads of each file. Copy it at once, because it is shown only this once, and send it yourself. **End link** stops further downloads. Details: [manual for administrators](MANUAL_ADMIN.md#give-away-review-copies-and-gifts).

## Continue later

Open **PubliLeaf → My books** and click the button next to the book, for example **Choose sample**. You land on the step that is due. **PubliLeaf → Help** sums up the steps.

## More settings

**More settings** at the foot of each step opens the one-page editor. If you may publish, the link reads **More settings (series, shop links)** and the editor also holds these fields of the public entry. There you can also:

- change the working title,
- upload a new edition (**Save replacement edition**),
- select an older file again under **Previous book editions**,
- choose sample sections by number, for example `1-4, 7`,
- for comics and fixed-layout EPUB, download a **full copy with a watermark**, for example for test readers (text up to 60 characters). For a large book this can take a few minutes; keep the page open until the download starts. If it stops with an error of the web server, tell your administrator.

**Continue with the publishing assistant** takes you back. Both views show the same book name and reading sample. If you entered or ticked something in a step and did not save it yet, your browser asks before it leaves the step.

## Questions

**Can someone read my whole book?** No. The original file is not publicly reachable. Only the approved sample is visible.

**Does the watermark prevent copying?** No. It discourages, but it cannot stop copying or photographing.

**I uploaded a new version. Why is the old sample still shown?** The old sample stays until the new one is published or the old one is withdrawn.

**“This draft changed.”** It was edited in another window or by someone else. Reload the page and check the current state.

**A file is rejected.** The message says what is wrong and what to do about it. Usually no draft was created. Look in your book list under **Not online yet**: if only saving failed, a draft without a book file can remain.

**“Choose at least one section and at most …”** Nothing is ticked, or too much. Part of the book has to stay private. In the one-page editor, also check that each number is inside the book and appears once.

**“This selection shows too much of the book.”** The sample is too long. Choose fewer or shorter sections.

**A message ends with a code.** This happens only for a rare reason without its own explanation. Pass the code to the person who manages your website.

All codes: [Plugin reference](PLUGIN.md#error-codes).
