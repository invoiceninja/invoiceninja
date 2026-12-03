# invoiceninja/gallery-rules

The one rule set for Invoice Ninja gallery items (PLAN.md sections 4 and 5b): the gallery runs it at submit, the Invoice Ninja server at import. PHP 8.2+, one dependency (`masterminds/html5`, already in the IN server).

```php
$result = InvoiceNinja\GalleryRules\Validator::validate('template', $content);
$result->passes();   // no errors
$result->errors();   // reject: list of Finding (code, message, field)
$result->flags();    // for moderation

InvoiceNinja\GalleryRules\ContentHash::of($content);  // "sha256:…", to verify a pasted envelope
```

`fixtures.json` is the executable spec: each named fixture is `{kind, content, errors, flags}` with the exact sorted error and flag codes. Any rule change updates the fixtures first, then both codebases (the URL rule contract in PLAN.md section 4). Lives in `user-portal/packages/` until it is extracted for the server (question 33).
