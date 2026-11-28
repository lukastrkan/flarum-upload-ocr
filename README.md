# Upload OCR Search for Flarum

Makes the contents of [fof/upload](https://github.com/FriendsOfFlarum/upload) attachments searchable from the regular Flarum discussion search. Optionally, all discussion search goes through Manticore with Czech stemming.

- **PDFs** are read with `pdftotext`. Only pages without a text layer (scans) are rendered at 300 DPI and sent to the OCR model.
- **Photos and scans** (PNG, JPEG) go to the OCR model. EXIF rotation is applied first and the image is scaled to about 4.1 MP.
- **Text files** (plain, Markdown, CSV) are indexed as they are.

OCR uses [OCRia-1](https://ollama.com/llamaindex/ocria-1) through [Ollama](https://ollama.com). Any Ollama vision model that transcribes a page image works.

## How it works

`upload-ocr:index` runs every minute from the Flarum scheduler. A lock makes sure only one run happens at a time. Each run indexes files attached to posts that have no text yet. The text goes into `upload_ocr_texts`, which has a MySQL/MariaDB FULLTEXT index.

A discussion search also matches discussions that have a visible post with a matching attachment. An attachment counts only if the user can download it, following the same rules as fof/upload:

- the user needs the `fof-upload.download` permission;
- the file must not appear in a restricted tag where the user lacks `tag{id}.fof-upload.download`.

Search never shows the extracted text. It only decides which discussions match.

A file that fails 3 times is skipped. Its error is kept in `upload_ocr_texts.error`.

## Czech search with Manticore (optional)

MariaDB fulltext only matches exact word forms: "smlouvy" does not find "smlouva". If `MANTICORE_HOST` is set, discussion search goes through [Manticore Search](https://manticoresearch.com) instead:

- `stem_cz` stemming handles Czech inflection (smlouva, smlouvy, smlouvami);
- typo tolerance (`fuzzy`) covers what the light stemmer misses (smlouvě, nájemník) and plain typos;
- diacritics are ignored (`najemni smlouva`);
- all words must match.

Manticore only ranks post IDs. Flarum decides visibility through `whereVisibleTo` and the download rules above. Attachment text is in its own table and is only searched for actors allowed to download.

Posts are indexed as they are saved, edited, hidden or deleted, and again once their attachments are OCR'd.

The index is derived data, so Manticore needs no persistent storage. The scheduler keeps it whole:

- every minute, `upload-ocr:search-rebuild --if-missing` rebuilds tables that are gone (first setup, or a Manticore restart on ephemeral storage);
- every night at 04:00, a full rebuild repairs updates lost while Manticore was down.

If Manticore fails, search falls back to the MariaDB path for 60 s and logs a warning. To rebuild by hand:

```sh
php flarum upload-ocr:search-rebuild
```

```yaml
# docker-compose; in Kubernetes a sidecar with an emptyDir works the same way
manticore:
  image: manticoresearch/manticore:latest
```

It uses about 60 MB of RAM for a forum-sized index. Manticore advises against network filesystems (NFS) for its data, which is another reason to keep it ephemeral.

## Requirements

- Flarum 2, fof/upload 2, MySQL or MariaDB. On SQLite, PostgreSQL or CJK search mode, search works as in core and attachments are not matched.
- `pdftotext` and `pdftoppm` from poppler-utils (`apk add poppler-utils`).
- A running Ollama. A GPU is optional: on CPU it is slower but runs in the background. A missing model is pulled on the first OCR request.
- The Flarum scheduler running (`php flarum schedule:run` every minute).

## Configuration (environment variables)

| Variable | Default | |
|---|---|---|
| `OCR_OLLAMA_URL` | *(empty, OCR disabled)* | e.g. `http://ollama:11434` |
| `OCR_MODEL` | `llamaindex/ocria-1` | |
| `OCR_MAX_PAGES` | `20` | Maximum scanned pages OCR'd per PDF. Text-layer pages are not counted. |
| `OCR_TIMEOUT` | `900` | Seconds per page. Raise it for CPU-only Ollama and dense pages. |
| `MANTICORE_HOST` | *(empty, MariaDB search)* | e.g. `manticore`. Must also reach PHP-FPM (`env[...]` in the pool config). |
| `MANTICORE_PORT` | `9306` | MySQL protocol port |
| `MANTICORE_TABLE_PREFIX` | `flarum_` | Tables `<prefix>posts` and `<prefix>attachments` |

Photos larger than about 13 MP need more than 128M of PHP memory to decode. Raise `memory_limit` if the error says so.

The admin stats page reads these variables in PHP-FPM. FPM clears the environment by default, so pass them through in the pool config (`env[OCR_OLLAMA_URL] = $OCR_OLLAMA_URL`, and so on).

## Admin page

The extension's page in the admin shows:

- **OCR:** files done, pending, failed and given up; pages OCR'd; average and slowest seconds per page.
  - If the slowest page comes close to `OCR_TIMEOUT`, it shows a warning with a suggested value.
- **Ollama:** whether it is reachable and has the model pulled.
- **Recent failures** with their errors, and a button that retries them.
- **Search:** whether Manticore is reachable, how many documents it holds, and when the index was last rebuilt.
- A warning when the scheduler hasn't run recently.

## Commands

```sh
php flarum upload-ocr:index              # index everything pending (what the scheduler runs)
php flarum upload-ocr:index --file=42    # (re-)index specific files, even if done or given up
php flarum upload-ocr:index --limit=10
```

## Tests

`tests/e2e/run.sh` starts Flarum, MariaDB, Manticore and a stub Ollama in Docker. It uploads files through the real API and checks extraction, search and the permission rules. The search checks run twice, once through Manticore and once with Manticore stopped (database fallback). It also checks that index updates reach Manticore. `FLARUM_IMAGE` picks the image to test.

## License

MIT. The OCRia-1 model has its own license: free for research and personal use, and for organizations under $2M revenue and $2M funding.
