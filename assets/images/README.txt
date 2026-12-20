LETTERHEAD LOGO
===============

Put the university crest in this folder as:

    unime-logo.png      (or .jpg / .jpeg / .gif)

It then appears at the top left of every generated document: the placement
agreement, the revision notice, the rejection notice and the completion
certificate. Nothing else needs changing.

Size: anything from about 300px wide upward is fine. It is scaled to 84px in
the document, so a larger source just means a sharper print. A square image
matching the crest's own proportions sits best beside the university name.

If no file is here the letterhead still renders, just without the crest — a
missing logo never breaks a document.

The text beside the logo — university, department, address, website — is set
in the LETTERHEAD constant at the top of includes/PdfGenerator.php. Edit it
there and every document follows.
