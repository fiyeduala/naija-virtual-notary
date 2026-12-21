<?php

namespace App\Exceptions;

/**
 * The client's PDF was filled in with a PDF app, and this server cannot merge
 * what was typed into the page.
 *
 * Sealing it anyway would produce a copy with the client's details missing —
 * the editor shows them, the sealed file would not — and the client would be
 * told it is finished. So it is refused, the same way and through the same
 * catch as a PDF the sealer cannot open at all.
 */
class DocumentHasFilledLayerException extends DocumentNotImportableException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct($previous);

        $this->message = 'This PDF was filled in with a PDF app, and what was typed into it sits in a '
            . 'layer on top of the page. This server cannot merge that layer into the sealed copy, so '
            . 'sealing now would lose the client\'s details. Nothing has been lost — the document is '
            . 'still here and your placements are saved. Ask the client to open it, choose Print, '
            . 'and save it again as a PDF (that fixes what they typed into the page), then replace '
            . 'the document and seal again. An administrator can also do this for them.';
    }
}
