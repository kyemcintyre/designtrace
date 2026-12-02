# CLAUDE.md

Guidance for Claude Code working in this repository.

## What this is

**DesignTrace**: a Dolibarr ERP/CRM module that tracks CAD designs, their revisions and the
dependencies between them, and links released revisions to Dolibarr's sales, MRP and support
records. Public repo (GPL-3.0-or-later), intended for Dolistore later. CAD-agnostic: FreeCAD,
Fusion, SolidWorks or plain PDFs all work; nothing requires a CAD plugin, git or automation.

The full design spec is the doc "DesignTrace — Dolibarr CAD Design Module":
https://claude.ai/artifact/VqHHcUWuZMMkj7CCUdZAU4 (data model diagram, every feature, build
phases). Treat it as the source of truth for scope; this file is the summary.

Owner and creator: Kye McIntyre (Kye's Workshop, kyemcintyre.net); module descriptor, README and
headers credit him (Module Builder's upstream copyright lines stay, as GPL requires). He prefers working step by step, checking
each step before the next, and wants **whole files** shown when a file changes, not snippets.

## Layout and environment

- The repo is mounted as Dolibarr's `custom/` folder (`/var/www/html/custom`), so the module
  itself lives in **`designtrace/`** (created by Module Builder, version from release tags,
  picto `fa-drafting-compass`, family products). Module id **210217**, from Kye's reserved range
  **210217-210226** on https://wiki.dolibarr.org/index.php/List_of_modules_id (the other nine are
  free for his future modules). Rights are `210217xx`. Development builds and 0.1.0 used 500200
  (rights `500200xx`); `modDesignTrace::migrateRightsFromOldModuleId()` moves those grants on
  activation. Never refer to right ids in code or tests: tests use `rightId('design/read')`.
- `.devcontainer/`: Dolibarr **24.0.2** on PHP 8.2 (`dolibarr/dolibarr:24.0.2-php8.2`),
  MariaDB 11.4, Adminer, Mailpit, Xdebug, Node, gh, Claude Code.
  - Dolibarr http://localhost:8080 (admin / admin), Adminer :8081 (server `mariadb`,
    dolidbuser / dolidbpass), Mailpit :8025 (SMTP host `mailpit`, port 1025).
  - Dev-only credentials. `DOLI_INSTANCE_UNIQUE_ID` can be overridden in `.devcontainer/.env`.
  - Reset to a clean install: `docker compose down -v` in `.devcontainer/` on the host.
  - Debug: "Listen for Xdebug" in VS Code, then `?XDEBUG_TRIGGER=1` on the page URL.
- Minimum supported Dolibarr is **24.0.2** (production runs 24.0.2 on PHP 8.1, so keep code
  PHP 8.1-compatible).
- **Never commit** CAD files, database dumps or real customer data; `.gitignore` blocks
  `*.FCStd`, `*.step`, `*.sql`, `*.tgz` etc. (test fixtures only under `tests/fixtures/`).
  The module's own `designtrace/sql/*.sql` is allowed back in; Module Builder `*.back` files
  are ignored.
- Inside the container Apache answers on **http://localhost** (port 80); 8080 is only the
  host mapping. CLI scripts run as `www-data` (`su -s /bin/sh www-data -c php < script.php`)
  and include `/var/www/html/master.inc.php`; wrap test data in `$db->begin()` /
  `$db->rollback()`. PHP errors from Apache go to the container's stderr, so replay a page
  through the CLI to see a fatal error.

## Data model (agreed)

- **Design**: the container, serial `DSN-0001`. Customer, project, ownership, licence,
  confidential flag, status.
- **Component**: one object with a type: **part** `PRT-`, **assembly** `ASM-`, **drawing**
  `DRW-` (drawing subtype concept / proof / TDS). Numbers are **globally unique** (one
  sequence per type, across all designs). Each component belongs to exactly one design, but can
  be used or referenced from other designs (shown there read-only as External dependencies).
- **Component revision**: rev, status (Draft, In review, Released, Declined, Obsolete), release date,
  notes, ECO, customer approval, material/process/machine. Released revisions are read-only;
  revisions are managed **manually** (no git, no automation).
- **Revision file**: role **source** (FCStd), **presentation** (STEP, 3MF, PDF) or
  **production** (slicer projects, G-code; never client-visible), path, SHA-256, visibility.
- **Component link**: parent revision → child revision, type **Uses** / **Depicts** /
  **References**, holds the flag. Links pin an exact child revision and may cross designs.
- **Change order (ECO)** `ECO-0001`: reason, requester, approver, Draft → Approved →
  Implemented → Closed; can be raised from a ticket; optional setting to require one to release.
- **Licence template**: versioned wording + enforced permissions (personal/commercial use,
  resell/transfer design, modify, source deliverable, exclusive, attribution, portfolio use).

**Dependency flagging is strict**: a new released revision of a child flags every parent whose
latest revision links to an older one (Uses, Depicts and References alike) as **Needs update**,
propagating upward. Cleared by releasing a parent revision on the new child, or "Acknowledge:
no change needed" with a note. Shown on the component, rolled up to the design, and on a global
list.

## Integrations (agreed)

Dolibarr's linked-objects system, pinned to revisions: quotes (any component, client-visible
toggle, carried to the order), orders (drawings, parts, assemblies; per-file visibility Hidden /
Visible now / Visible on completion; delivered files locked to the revision, with an explicit,
logged "Update delivered revision" on closed orders), invoices, projects, MRP BOMs (warning when
the assembly is flagged), tickets (quality history, raise an ECO, share files). Client files
reach customers through Dolibarr's Web portal **and** a REST API for the My workshop portal on
kyemcintyre.net (short-lived signed download links, one download log). Also planned: proof
approval in the portal, reorder from a delivered revision, CAD time tracking on timesheets,
portfolio consent, opening STEP/3MF in the portal's 3D viewer.

## Build phases

1. Core objects (Design, Component, ComponentRevision), workflow, numbering. **Done.**
2. Files: roles, hashing, read-only released revisions. **Done.**
3. Links and flagging. **Done.**
4. Dolibarr links (quotes, orders, invoices, projects, BOMs, tickets). **Done.**
5. Client visibility, Web portal section, REST API, download log. **Done.**
6. ECOs and licence templates. **Done.**
7. Workshop features (proof approval, reorder, time tracking, ownership, portfolio, viewer). **Done.**

## Phase 1 as built

All three objects have `entity` (multicompany) and extrafields, and ref unique per entity.

- **Design** (`llx_designtrace_design`): label, fk_soc, fk_project, fk_user_designer
  (defaults to the creator), description, notes.
  Draft (0) → Active (1, by Validate, which assigns `DSN-0001`) → Archived (9), reactivatable.
  Drafts are `(PROVn)`. Cannot be deleted while it has components. Card lists its components.
  Optional Quote / Order on the create form (filtered to the chosen customer), stored as
  Dolibarr linked objects (`element_element`, type `designtrace_design`); `Design::create()`
  checks `linked_objects` (same customer; fills empty customer/project). Quote and order cards
  get a "Create design" button (hooks `propalcard`/`ordercard` in
  `class/actions_designtrace.class.php`, `?action=create&origin=propal&originid=ID`) and list
  linked designs via `design/tpl/linkedobjectblock.tpl.php`.
- **Component** (`llx_designtrace_component`): fk_design (FK), type 0 part / 1 assembly /
  2 drawing, drawing_type 1 concept / 2 proof / 3 TDS (required for drawings only), label,
  fk_product, sourcing (1 print / 2 make / 3 buy), finish, weight (g); sourcing, finish and
  weight are hidden and cleared for drawings, drawing type for the others. **Numbered and Active at creation** (files are named after the number), status
  Active (1) / Obsolete (9), no draft. Type cannot change once numbered. One global sequence
  per type (`mod_component_standard`). Card lists its revisions.
- **ComponentRevision** (`llx_designtrace_componentrevision`): fk_component (FK), rev
  (default next letter A…Z, AA; unique per component), ref = component ref + `-` + rev
  (`PRT-0001-A`, no numbering module), change_reason (1 initial … 6 other), change notes
  (description), material, process, machine, date_release, fk_user_release. Print settings
  (layer height, nozzle, infill, print time, filament) were removed at Kye's request: they are
  MRP information, and the slicer project (production file) holds them. Draft (0) ⇄ In review (1) → Released (2) →
  Obsolete (9, undoable); In review → Declined (8, final) when the customer requests changes. Release needs the separate `componentrevision release` right and
  fires `DESIGNTRACE_COMPONENTREVISION_RELEASE` (hook for phase 3 flagging). Released is
  read-only and undeletable. One draft/in-review revision per component at a time. "New
  revision from this one" (clone) copies notes and material/process/machine,
  not the change reason.
- Design and Component cards show the first image of the Documents tab as banner thumbnail
  (`designtraceBannerWithThumbnail()`). Deleting any object deletes its documents folder.
- **RevisionFile** (`llx_designtrace_revisionfile`, phase 2): one row per file of a revision
  (fk_revision FK, filename unique per revision, role 1 source / 2 presentation / 3 production,
  format, filesize, sha256, visibility 0 hidden / 1 now / 2 on completion for phase 5). Files
  live in `documents/designtrace/componentrevision/<revision ref>/` and are only added or deleted
  through `ComponentRevision::addFile()` / `deleteFile()` (also `verifyFiles()`, `isLocked()`,
  `countFiles()`, `getPreviousRevision()`). The revision's Documents tab is replaced by a Files
  tab (`componentrevision_document.php`): multi-upload with a role or automatic, role change,
  Verify, comparison with the previous revision, download through `document.php`.
  - Names: prefixed with the component number (`PRT-0001-bracket.fcstd`) unless they already
    start with it; same name replaces (unlocked only). Executable extensions refused as core does.
  - Roles guessed from extension lists in the setup (defaults in `RevisionFile::DEFAULT_EXT_*`);
    a `.3mf` with slicer settings or G-code inside is production; unknown = presentation.
  - Locked once Released or Obsolete: no upload, replace or role change. Deleting needs the
    `componentrevision deletereleasedfile` right and a reason, and is logged as an event on the
    revision (`AC_DESIGNTRACE_FILE_DELETE`). The revision card no longer includes
    `actions_builddoc.inc.php` (its `remove_file` would bypass the lock).
  - Renaming: `ComponentRevision::renameFile()` moves the file on disk, its `revisionfile` row and its `ecm_files`
    entry together, with the upload naming rules, the extension kept and the SHA-256 unchanged; a clash with
    another file of the revision is refused. Same right as deleting: `componentrevision deletereleasedfile` for a
    released revision (with a reason, logged as `AC_DESIGNTRACE_FILE_RENAME`); an unlocked revision takes the write
    right or that one. Old download log rows keep the name the file had then.
  - Navigation: `designtraceBreadcrumb()` (lib/designtrace.lib.php) puts Design › Part links at the top of the banner
    on the revision and component pages (card, note, agenda, files), each only when the user can read it.
  - Unlocking: staff (no `socid`) with the module-wide `unlock unlock` right can reopen a Released or
    Obsolete revision to Draft (`ComponentRevision::unlock()`) and reactivate an Archived design
    (`Design::unlock()`). A reason is required and logged as an event (`AC_DESIGNTRACE_REVISION_UNLOCK`,
    `AC_DESIGNTRACE_DESIGN_UNLOCK`). The design card's core `confirm_reopen` is blocked so it cannot bypass this.
  - Max size: setup `DESIGNTRACE_MAX_UPLOAD_MB`, else and never more than PHP
    upload_max_filesize / post_max_size (Dolibarr's MAIN_UPLOAD_DOC is not used here).
  - Settings: `DESIGNTRACE_ROLE_EXT_SOURCE|PRESENTATION|PRODUCTION`, `DESIGNTRACE_3MF_NO_DETECT`,
    `DESIGNTRACE_FILE_NO_PREFIX` (stored negated, switches reversed, so unset = on),
    `DESIGNTRACE_RELEASE_REQUIRES_SOURCE` (release refused without a source file; otherwise the
    release popup only warns). Changing the rev of a draft renames its files folder.
- **ComponentLink** (`llx_designtrace_componentlink`, phase 3): fk_parent → fk_child
  (revisions), link_type 1 Uses (assembly → part/assembly, qty) / 2 Depicts (drawing →
  part/assembly) / 3 References (any), note, flag_status 0 none / 1 Needs update / 2 Indirectly
  affected / 3 Acknowledged, flag_note ("PRT-0002 A → B", "via ASM-0001"), ack fields
  (fk_ack_revision = child revision acknowledged). Children can be draft, in review or
  released (not obsolete); a parent cannot be submitted for review while a child is a draft,
  nor released while a child is not released (`getBlockingChildren()`, buttons disabled with
  the reason), a child cannot go back to draft while a parent is in review, and a linked
  draft cannot be deleted. One link per child component per parent
  revision; no cycles between components; links are edited on draft/in-review parents only. "New revision from this one" copies links (same pins); drafts
  show "Rev X available" (only when the current revision is newer than the pin) with Pin / Pin all.
  - Current revision of a component = its latest released one (`getCurrentRevisionIds()`).
    Only links of current revisions carry flags. `ComponentLink::recomputeFlags()` recomputes
    everything (direct, then indirect propagated upward, acknowledgements) and runs after
    release, obsolete, undo obsolete, link add/update/delete and acknowledge.
  - Acknowledge needs the `componentrevision acknowledgeflag` right and a note; only direct
    flags can be acknowledged; the next child revision flags again.
  - Shown on the revision card (links block, release warning for outdated pins), component
    card (flag box, Where used), design card (roll-up, External dependencies) and the global
    `needsupdate_list.php` (left menu "Needs update"). Display code in `lib/designtrace_links.lib.php`.
- **Dolibarr document links** (phase 4, `class/doclinks.class.php`): revisions link to quotes
  (any component, any open status), orders and invoices (any component, released), BOMs (assemblies,
  released) and tickets (released) through `llx_element_element` (document as source, target
  `designtrace_componentrevision`; use `$doc->getElementType()`, e.g. BOM is `bom_bom`).
  Added from the revision card ("Link to a document"); shown on the document side by
  `componentrevision/tpl/linkedobjectblock.tpl.php` with "newer revision available" and flags.
  The trigger `interface_99_modDesignTrace_DesignTraceTriggers` (ORDER_CREATE, BILL_CREATE)
  copies revision and design links from the quote/order the new document is made from. The
  `bomcard` hook (formObjectOptions) shows the BOM's assembly revision with warnings. Component
  has `fk_project` (defaults to the design's). The design-level quote/order link stays as is.
- **API first.** The REST API is the main customer portal (Kye's Go backend for My workshop
  calls it on behalf of customers); Dolibarr's Web portal is a second client. Both go through
  `class/customerportal.class.php` (`DesignTraceCustomerPortal`): `fetchDocuments()` builds the
  customer's view (quotes/orders/tickets with files, licences, proofs, consent designs, reorder),
  and `setConsent()`, `reorder()`, `getAcceptancePdf()` run the actions that check the customer
  first. New customer features go there and into the API first, then the Web portal renders them.
  API reference for the Go side: `designtrace/API.md` (keep it in step with the endpoints).
  `GET customers/{socid}/documents[/{element}/{docid}]` is the main call (with `todo` counts);
  `GET .../licences/{designid}/pdf` streams the customer's licence copy (also on the Web portal).
- **Client visibility and portals** (phase 5, `class/clientaccess.class.php`, one rule set for
  both portals): a customer sees a file when its revision is linked to one of their quotes,
  orders or tickets (not draft/cancelled), the link is client-visible
  (`llx_designtrace_docaccess`, no row = visible), the file is a **presentation** file (production
  never; source not until licences, phase 6) and its visibility is Visible now, or Visible on
  completion and the order is delivered (closed, status 3). Visibility is set on the Files tab
  (right `componentrevision managevisibility`, allowed on released revisions too); the revision
  card's "Customer access" block switches links on/off and shows the files shown per document.
  - Delivered orders: links are locked (unlink refused on the revision card, lock icon on the
    order; linking another revision of the same component refused). "Update delivered revision"
    (right `componentrevision updatedelivered`, newer released revision, reason, optional keep
    old visible) links the new one, hides the old one (kept as history) and logs
    `AC_DESIGNTRACE_DELIVERED_UPDATE` on the order.
  - Web portal: hooks `initController` (context `webportaldao`) registers controller
    `designfiles` (`webportal/designfiles.controller.class.php`, list grouped by document,
    downloads served and logged by the controller), `PrintTopMenu` adds the menu entry,
    `printFieldListTitle/Option/Value` (context `webportal`) add a Design files column to the
    quote and order lists. Setting `DESIGNTRACE_WEBPORTAL_HIDE` (negated, on by default).
  - REST API (`class/api_designtrace.class.php`, class `DesignTrace` so routes are
    `/api/index.php/designtrace/...`): `GET customers/{socid}/files[?element=quote|order|ticket]`,
    `GET customers/{socid}/documents/{element}/{docid}/files`,
    `GET customers/{socid}/files/{fileid}/link[?element&docid&actor]`,
    `GET customers/{socid}/downloads`; right `clientfiles api` for the service user (an external
    API user is limited to its own socid). Links point to `public/download.php`: HMAC-SHA256
    (secret `DESIGNTRACE_LINK_SECRET`, made on first use) over file, customer, document, actor,
    entity, expiry; lifetime `DESIGNTRACE_LINK_TTL` (default 300 s); rules re-checked at download.
  - Kye's Dolibarr is **not reachable from outside**: the My workshop Go backend fetches every file
    itself with `GET customers/{socid}/files/{fileid}/content[?element&docid&actor&client_ip&user_agent&inline=1]`.
    Same access as `/link` (`checkCustomer()` then `getDownloadableFile()`); JSON errors before any
    data (400 bad type or inline on a non-3D file, 403, 404 not visible or missing on disk); the
    response is the raw file via `sendFile()` (exits, so Restler never encodes it) with
    `X-Content-SHA256`, `X-DesignTrace-File-Id`, `X-DesignTrace-Revision` (the ref) and
    `X-DesignTrace-Revision-Id` (the rowid, which the portal backend uses to tell whether the customer
    holds that revision as delivered; built in `DesignTraceClientAccess::fileHeaders()`). Logged with channel
    `apidirect` ("API (direct)"); `client_ip` (checked with `FILTER_VALIDATE_IP`) and `user_agent`
    (255 chars) go to the log only, falling back to the caller's. Signed links, view links and
    `DESIGNTRACE_VIEWER_ORIGINS` stay for installs whose Dolibarr is public.
  - For the same reason, the POSTs for licence acceptance, consent and proof decisions take
    optional `client_ip` / `user_agent` (`DesignTraceClientAccess::resolveClientIp()` /
    `resolveUserAgent()`): recorded as evidence (acceptance row and PDF, consent log, approval log,
    ticket IP) instead of the backend's own, never used for access.
  - Download log `llx_designtrace_download` (no FKs, outlives files): channel webportal/api/viewer/
    apidirect, actor (`portal:<login>` or the API's actor), IP, user agent (`logDownload()` takes
    optional `$ip`/`$useragent` for a proxying backend). Shown on the Files tab (count per
    file, latest 50).
- **Paid design-only orders close themselves** (setting `DESIGNTRACE_CLOSE_PAID_DESIGN_ORDERS`, off by default,
  `class/orderclosing.class.php`): on `BILL_PAYED` each order the invoice was made from is closed (`cloture()`, no
  rights check) when a revision is linked to it, every line is a service (type 1; 9 special lines aside) and its
  invoices are all paid in full or closed writing off only a discount, bank charges or tax withheld (credit notes and abandoned
  ones aside) and come to the order's total incl. tax (deposit + final). A close whose `ORDER_CLOSE` trigger fails
  still stands inside the payment's transaction (nested rollback is a no-op), so the status is re-read before logging. That delivers its revisions and "Visible on completion" files after a card payment through the
  portal. Never fails the payment: a refused close is only logged. Orders with goods close through shipments.
- No automated customer emails (Kye's decision): he tells customers with Dolibarr's own "Send
  email" on the quote/order. Do not add email on release, visibility change or delivered update.
- **Change orders** (phase 6, `ChangeOrder`, `llx_designtrace_changeorder`): `ECO-0001` given at
  creation (`mod_changeorder_standard`; ref has no `(PROV)` default or core renames the object),
  summary (label), reason 1 customer … 6 other, customer, requester, description. Draft (0) →
  Approved (1, right `changeorder approve`, stores approver and date, needs an affected component)
  → Implemented (2) → Closed (3); Cancelled (9); Reopen steps back. Affected components
  (`llx_designtrace_changeorder_component`) editable while Draft/Approved; Needs update flags are
  suggested. Revisions have `fk_eco` (open ECOs only, adds the component if missing, not copied by
  clone, except from a Declined revision while its ECO is open); history shows "from ECO-0012: summary" (`designtraceRevisionCause()`). Setting
  `DESIGNTRACE_RELEASE_REQUIRES_ECO`: a revision after the first needs an Approved/Implemented ECO.
  "Raise ECO" on tickets (hook `ticketcard`) links the ticket and adds the components of revisions
  linked to it. Update delivered revision can name an ECO.
- **Licences** (phase 6): `Licence` template (code `ref`, name, Enabled 1 / Disabled 9; deletable
  only if never used) with `LicenceVersion`s (`CODE-vN`, wording html with {customer} {design}
  {revision} {date} {scope}, perm_personal/commercial/resell/modify/source/exclusive/attribution/
  portfolio, change note; Draft 0 editable → Current 1 → Superseded 9, read-only). "New version"
  copies the current one; one draft at a time. Five starter templates (FULL, PERSONAL, COMMERCIAL,
  EXCLUSIVE, PRINTS) are created on activation when none exist, with placeholder wording.
  Rights `licence read/write/delete` (versions use them too).
  - Design `fk_licence`; a quote/order can override it for all its designs
    (`llx_designtrace_doclicence`, "Licence" row on the quote/order card via `formObjectOptions`/
    `doActions` hooks). `class/licensing.class.php` (`DesignTraceLicensing`): designs of a
    document (direct links and linked revisions), the licence that applies, the version that
    counts (accepted one, else current; an acceptance under another template does not count).
  - Source files reach a customer (quotes/orders only) when that version has `perm_source`.
  - Acceptance (`llx_designtrace_licenceaccept`, no FKs): Web portal Design files page (tick +
    Accept) or API `POST customers/{socid}/documents/{quote|order}/{docid}/licences/accept`
    (design_id, version_id must still be the one that counts, else 409); list with
    `GET .../licences`. Logs version, who, channel, IP, user agent, wording SHA-256 and writes a PDF
    (`<REF>-licence-<DSN>-<CODE-vN>.pdf`) in the document's folder (quotes: `documents/propale/`).
    ORDER_CREATE copies the quote's override, acceptances and PDFs to the order.
- **Home page** (`designtraceindex.php`): counts, open ECOs, designs in progress (draft designs or
  revisions in draft/review), latest downloads. **Download log** page (`download_list.php`, left
  menu): filters and CSV export (`action=exportcsv` + token).
- Not yet: acceptance tied to Dolibarr's own online quote signature (customers accept on the
  Design files page or through the API); per-design "optional" licence permissions (make a variant
  template); linking from the document side (only from the revision, plus "Create design").
- **Ownership and confidential** (phase 7): Design `ownership` 1 customer / 2 workshop (default) /
  3 shared; workshop-owned never delivers source files, whatever the licence
  (`Design::ownershipAllowsSource()`, used by `allowsSourceFiles()`). `confidential`: only the
  designer, the creator and right `design readconfidential` see the design, its components and
  revisions: `Design::checkObjectAccessOrDie()` on every card/tab, `Design::sqlConfidentialFilter*()`
  on lists, home page, Needs update and download log, and the `downloadDocument` hook (context
  `document`) on document.php.
- **Portfolio consent** (`class/portfolio.class.php`): Design `portfolio_consent` 0 not asked /
  1 granted / 2 refused, changed only by `DesignTracePortfolio::setConsent()` (logged in
  `llx_designtrace_consent`: channel backoffice/webportal/api/licence, actor, document, IP).
  Recorded on the quote/order card row or the design card, by the customer on the Design files
  page or `GET/POST customers/{socid}/documents/{quote|order}/{docid}/consent`. Accepting a licence
  with `perm_portfolio` grants it only when not asked yet. Gallery = active, not confidential,
  granted; images of the design's Documents tab (`ecm_files`); `GET portfolio` and
  `GET portfolio/{designid}/images/{imageid}/link` (internal service user), served inline by
  download.php (`t=portfolio`, not logged), or streamed to a proxying backend with
  `GET portfolio/{designid}/images/{imageid}/content` (inline, `X-Content-SHA256`). A clone starts "not asked".
- **Proof approval** (`class/proofapproval.class.php`): revisions of proof drawings visible to the
  customer, in review or released: Approve or Request changes (comment required) on the Design
  files page or `GET .../documents/{element}/{docid}/proofs`, `POST .../proofs/{revid}/decision`.
  Revision `customer_approval` 0 awaiting / 1 approved (final for that revision) / 2 changes,
  with date and actor, set by SQL (released revisions stay read-only to staff); history in
  `llx_designtrace_approval`, events `AC_DESIGNTRACE_PROOF_*`. Changes requested on an **In review**
  revision make it **Declined** (status 8, `ComponentRevision::markDeclined()`): final (unlock refuses it), read-only,
  never released, not linkable, blocks a parent's review and release; listed in staff triage `declined` until a newer
  revision of the component exists (one declined with a parent has `declined_with` and its date from the cascade's event). **The decline cascades** (`ComponentRevision::declineWithChildren()`, both decision
  paths): the revisions it links to that are still In review are declined too, down the tree **within the same design**
  (components of other designs are never touched), put under the request's
  ECO when they have none (and it is open), with an `AC_DESIGNTRACE_REVISION_DECLINED` event; left alone are children
  flagged `needs_approval` (the customer decides on them) and children another draft/in-review parent outside the
  decline still pins. Cloning keeps links to a declined child (context `keepdeclinedpin`), pinning its newest draft/
  in-review revision instead when one exists, and cloning a declined revision moves draft parents' pins to the new one,
  so new revisions can be made in any order. On a revision already Declined (declined before the cascade, or whose
  children went back in review) "Decline linked revisions" on its card (release right; shown only when something would
  be declined, with a confirmation listing it: a dry run, `$dryRun`) or `POST staff/revisions/{revid}/decline-linked`
  (`dry_run`) runs the cascade again; the fix is "New revision from this one", which keeps the declined revision's ECO
  while that ECO is open (so the next ECO round is decided on it). A Released proof stays Released. A change request opens a ticket
  linked to the revision (default), a draft ECO or nothing (`DESIGNTRACE_PROOF_CHANGES_ACTION`).
- **Reorder** (`class/reorder.class.php`): delivered orders with delivered released revisions
  (client-visible links, i.e. after "Update delivered revision" the new one). Button on the order,
  Design files page, `POST customers/{socid}/orders/{orderid}/reorder`. Draft quote: same customer,
  project, lines and prices, linked to the order, its designs and those revisions; private note
  with material/process/machine and newer revisions. While a draft quote made from the order
  exists, customer requests return it (staff can always make another).
- **CAD time** (`class/cadtime.class.php`, block on design, component and ECO cards): Dolibarr
  time spent lines (`llx_element_time`) on a task of the object's project (component: the
  design's), default task "CAD: <design>" made on first use, user added as task contributor.
  `llx_designtrace_time` only maps lines to the object (`fk_design` for the roll-up). Needs right
  `projet time` (or all/creer); delete by the author until invoiced. Rates are Dolibarr's (service
  chosen when invoicing time, or one task per rate).
- **Project overview** (hook context `projectOverview`): `completeListOfReferent` adds designs, components and production
  jobs of the project (by `fk_project`, no amounts: `printOverviewProfit` keeps them out of the profit table),
  `getElementList` hides confidential designs and their components from users who cannot see them. Listed only:
  `exclude_select_element` keeps core's "link an existing element" select off them.
- **Web portal 3D viewer**: "View in 3D" next to STL, OBJ and 3MF files (`DesignTraceClientAccess::isPortalViewable()`) on
  the Design files page opens `action=viewer`, which loads `js/viewer3d.min.js` (three.js r187 + loaders, MIT, bundled with
  esbuild from `build/viewer3d/`: `npm install && npm run build` there; the folder is not shipped). It fetches the file from
  `action=view` (same access checks as a download, served inline, logged with channel `viewer`; S3 files redirect to a
  presigned URL, so the bucket must allow the portal's origin in its CORS rules). STEP/IGES stay download only.
- **3D viewer**: `GET .../files/{fileid}/link?purpose=view` (3D formats only): signed with the view
  flag, served inline, `Access-Control-Allow-Origin` for `DESIGNTRACE_VIEWER_ORIGINS`, logged with
  channel `viewer` (for the My workshop viewer; Dolibarr's Web portal has its own, above).
- Print settings (layer height... filament) were removed: MRP data, kept in the slicer project.
- Not yet: per-type prefix settings (prefixes are fixed in the standard rules; the generated
  "advanced" mask rules ignore type); release gated on customer approval of a proof; STEP/IGES in
  the Web portal's viewer (download only); designs tied to tasks (time uses the design's default task).

## Customer design library (issue #1, all 4 phases built)

REST-first, same conventions as above (`{socid}` from the caller, optional actor/client IP/user agent,
no automated emails). Reference for the Go side: `designtrace/API.md`.

- **Access bases** (`DesignTraceLibrary::fetchAccess()`): quote/order/ticket links, **project** link
  (`project` channel of `DesignTraceClientAccess::getChannels()`, linked from the revision card like
  the other documents) and **grants** (`class/grant.class.php`, `llx_designtrace_grant` +
  `_grant_pin`): whole design or components, one pinned released revision per component (moved only
  by `movePin()`), optional expiry, `revoke()` (ended grants stay). Grant files come through
  `fetchVisibleFiles()` with element `grant` (doc id = grant id): those of every released (or since obsoleted)
  revision of each pinned component, not just the pinned one; the pin only decides what counts as delivered. "Visible on completion" files of
  grants wait for a completed linked order or project of the customer (`isDesignCompleted()`).
  Both access and ended state are in the one resolver; **access ended** = only ended grants.
- **Delivered**: a revision is delivered when a linked order of the customer is closed (computed live
  in `getDeliveredRevisionIds()`) or a grant covers it (`llx_designtrace_delivered`, written by the
  grant class). No trigger writes it on order completion.
- **Licence anchored to design + customer** (`DesignTraceLicensing`): `getAcceptance($db, $socid,
  $designid)` ignores which document it was given through; `fetchDocumentLicences()` and
  `fetchDesignLicence()` (project/grant, no document) share `buildInfo()`. An acceptance counts only for
  the template that applies (an order override is a different template, so it needs its own).
  `forceReacceptance()` sets `date_revoked` (rows kept), `acceptDesign()` accepts without a document
  (PDF in the design's documents folder), `getAcceptancePdfPath()` finds the PDF whoever made it.
  **No download before acceptance** (`getDownloadableFile(..., &$blocked)` sets `'licence'`, the API
  answers 403); listings still show the files. Source files reach customers through quotes, orders,
  projects and grants when the design's licence allows them and it is not workshop-owned.
  `llx_designtrace_licenceaccept` has no unique key (ended acceptances are kept, so the same version can be accepted
  again after a forced re-acceptance); "already accepted" is checked against active rows. `getAcceptance()` takes the
  template, so acceptances under the design's template and a quote/order override live side by side. Existing databases
  pick up the new column/indexes from the `.key.sql` ALTERs on module re-activation.
- **Library** (`class/designlibrary.class.php`): list with filters and flags, design tree, revision,
  compare, newer revisions; confidential is a label only, archived designs stay, external components
  only with access. Endpoints in `api_designtrace.class.php` (`library`, `designs/{id}`,
  `revisions/{id}`, `components/{id}/compare`, `newer-revisions`, `designs/{id}/licence[/accept|/pdf]`).
- Revision `customer_note`: the customer release note (not cloned).
- API tests call the API class directly (`ApiLibraryTest`) with a stand-in `RestException` and
  `DolibarrApiAccess`: `api_access.class.php` registers Restler's autoloader, which breaks PHPUnit.
- **Approvals** (phase 2, `class/approvals.class.php`): revision `needs_approval` (default on for proof
  drawings, set in `create()`, any revision can be flagged); `release()` refuses while flagged and
  `customer_approval` is not 1. One approval covers all flagged **In review** revisions of the same ECO,
  or of the design when they have no ECO (`fetchScopeRevisions()`, only designs the customer reaches).
  `approve()` / `requestChanges()` write `llx_designtrace_approval` rows (element `eco`/`design`),
  stamp the revisions by SQL and add events. Requesting changes names revisions; with an ECO it calls
  `ChangeOrder::reopenForNewRound()` (steps closed/implemented back, Draft when possible, `round` + 1,
  entry in `llx_designtrace_changeorder_event`), else it creates a draft ECO (reason customer) and sets
  `fk_eco` on those revisions. The per-revision proof flow (`DesignTraceProofApproval::decide()`, ticket/ECO
  setting) still exists for proofs shown through a document.
  **Staff on behalf**: `DesignTraceApprovals::recordOnBehalf()` records an answer received outside the portal for
  one In review revision, flagged or not (an unflagged one, e.g. a part, stays unflagged so its next revisions are not
  held for approval; the card's form is folded on unflagged revisions) (channel `staff`, actor `staff:<login>`, a "received by/from" note is required,
  needs the `componentrevision release` right): same effects as the customer's own decision (approval unblocks
  release; changes decline the revision and reopen or open the ECO). Approval can cover just that revision or,
  with `$wholeScope`, every flagged revision waiting in the same ECO / design (same customer and entity, minus
  confidential designs the staff user cannot see), like the
  customer's own. Form on the revision card (`designtracePrintStaffDecisionForm()`, action `staffdecision`) and
  staff endpoint `POST staff/revisions/{revid}/customer-decision` (`recordStaffCustomerDecision()`).
- **Who may accept/approve**: thirdparty extrafield `designtrace_approvers` (created in `modDesignTrace::init()`,
  0 any user / 1 admins only); `DesignTraceApprovals::checkRole()`; the API takes `actor_role` and answers
  403 `role_not_allowed: ...` (the `approve`/`requestChanges` methods return -2 for it).
- `DesignTraceLibrary::fetchAttention()` (counts) and `fetchHistory()` (releases, approvals, acceptances,
  consent, downloads with actors; consent has no customer column, so it is shown per design reached).
  Design-level consent endpoints use `DesignTracePortfolio::setConsent()` with no document.
- **Change requests** (phase 3, `class/changerequests.class.php`): `report()` = ticket (types `DESIGN_PROBLEM` /
  `DESIGN_CHANGE`, inserted into `c_ticket_type` on activation) + draft ECO (reason customer) through
  `ChangeOrder::markCustomerRequest()`, which sets the ECO columns outside the Module Builder fields:
  `shareable`, `request_type` (1 problem / 2 change), `requested_by`, `fk_revision_source`, `fk_ticket`,
  `fk_order_source`, `fk_propal` (read with `getRequestInfo()`). The proof and approval "request changes"
  ECOs are marked the same way (shared automatically); staff ECOs are shared only with `setShareable()`.
  A problem may name a closed order of the customer linked to that revision. `withdraw()` cancels ECO
  (Draft only) and ticket (status canceled, public "withdrawn" message), timeline entry `withdrawn`.
  Comments are public ticket messages (`TICKET_MSG`); reference files are saved as `customer-<name>` in the
  ECO's documents folder (base64 through the API, `dol_move_uploaded_file()` neutralises executables).
  `ChangeOrder::linkQuote()` sets `fk_propal` (same customer); `approve()` is refused until that quote is
  signed or billed (`isQuoteSettled()`). `askAccess()` opens a ticket (default type) linked to the design
  from an access-ended design, the same one while open.
- **Staff endpoints** (phase 4, `staff/...` in `api_designtrace.class.php`, logic in `class/staffapi.class.php`
  `DesignTraceStaff`): called with the staff user's own API key, so rights are checked per endpoint with
  `checkStaff($object, $perm)` (never the `clientfiles api` right), external users are refused, confidential
  designs the user cannot see are 404 / left out (`Design::userCanSee()`, `getHiddenDesignIds()`).
  Triage, customer view (with per-file `reason_not_shown`), grants, file visibility, design and revision links
  (`DesignTraceStaff::linkDesign()` / `unlinkRevision()`, a project is now a link target too), revision edit and
  release, ECO approve/implement/close/shareable/quote, forced re-acceptance, metrics. Revision `date_review`
  (stamped in `validate()`) and ECO `date_closed` (stamped in `close()`) feed the turnaround and cycle-time
  metrics; older items have none and are not counted. Release note and `needs_approval` can only be edited
  before release.
- **Card UI** (staff): design card has the grants block (`lib/designtrace_grants.lib.php`: list, expiry, revoke, grant
  the whole design), and the component card the same block for that component (grants covering it; "Grant this
  component" makes a component grant, every release of it with its visible files; whole-design grants show there
  read-only, changed on the design card; a grant the customer already has in force is refused); ECO card has the customer-request block (`designtracePrintEcoCustomerRequest()`: origin, round,
  ticket, revision, shareable toggle, linked quote and whether it is settled, timeline); the revision card's Release
  button is disabled with the reason while `needs_approval` is on and the customer has not approved. Release note and
  needs-approval are ordinary card fields. A customer's reference file is saved on the ECO and copied to the ticket's
  Documents tab. Moving a pin to another revision is done through the staff API only.

## Revision credits (issue #21)

A per-design allowance of small post-delivery changes, a client-visible ledger. `class/credits.class.php`
(`DesignTraceCredits`), tables `llx_designtrace_creditgrant` and `_creditledger`, `design.cad_tier`, ECO columns
`credit_*`, UI in `lib/designtrace_credits.lib.php`.

- **Dormant until first delivery** (`DesignTraceLibrary::getDeliveredRevisionIds`): `sync()` activates grants, writes the
  `grant` ledger row, expires past-due grants (`expire` row). Balance is the sum of the ledger. Idempotent.
- **In the scheme** when the design has a `cad_tier` or any grant (`isEnabled`). Other ECOs approve as before.
- **The ECO is the transaction.** Approving a customer request on a delivered revision needs a decision (`decide()`):
  use (minor, balance >= 1, soonest-expiring first), bill (hourly at the tier's CAD rate) or waive (public reason).
  Staff may reclassify the size with a public reason. Problems are free unless staff mark them billable. One credit per
  ECO; later rounds are free unless `charge-round`. Staff pick the design on a multi-design ECO. Cancel or back to Draft
  from Approved refunds.
- **Customer request** (`report()`): `size` and `rate_ack` are required for a change after delivery (`size_required`,
  `bad_size`, `rate_ack_required` when it would be billed).
- **Grants**: default per tier on design validation, extra from order lines (product extrafields `designtrace_credits`,
  `designtrace_credit_months`) on ORDER_CLOSE; ORDER_CANCEL and a credit note reverse only the unused part. Expiry 0/1/3/6/12
  months from activation, date editable. Manual adjustments need a public reason; notes are public or internal (staff only).
- Rights `credit read/write/adjust`; settings `DESIGNTRACE_CREDITS_DEFAULT_*` and `DESIGNTRACE_CREDIT_RATE_PRODUCT_1/2`
  (Dolibarr services whose price is shown). No migration: existing designs get adjustments by hand.

## File storage: local or S3, per revision file

`class/storage.class.php` (`DesignTraceStorage`) and `class/s3client.class.php` (`DesignTraceS3Client`). Revision files only
(design/component/ECO Documents tabs, licence PDFs and ECO reference files stay on disk, served by core).

- `revisionfile.storage` `local` (default, the revision's documents directory as before) / `s3`, `storage_key` = object
  key `{prefix}{entity}/revisionfile/{file id}/{sha256}`, independent of the file name and revision ref (rename and rev
  change never touch the bucket; a replaced file gets a new key and its old object is deleted).
- Setup "File storage": `DESIGNTRACE_STORAGE_DEFAULT` (where uploads go), `DESIGNTRACE_S3_ENDPOINT` / `_REGION` (empty =
  us-east-1) / `_BUCKET` / `_PREFIX` / `_ACCESS_KEY` / `_SECRET_KEY` (both encrypted by core: names end in `_KEY`),
  `_VIRTUAL_HOST` (off = path style, for MinIO), `_LOCAL_NETWORK` (allows a private IP, `getURLContent()` `$localurl=2`),
  `_S3_CACHE_HOURS` (default 24). "Test S3 connection" writes, heads and deletes a test object. Works with AWS, R2,
  MinIO, B2, Wasabi.
- Client: SigV4 (tested against AWS's published examples), sent with core `getURLContent()` (AGENTS.md: no raw curl),
  bodies streamed with `$otherCurlOptions` (`CURLOPT_INFILE`/`CURLOPT_FILE`): large files never sit in memory. A PUT's
  payload hash is the file's SHA-256, so the store rejects a corrupted upload; the size is read back with HEAD.
  `MAIN_SECURITY_MAXFILESIZE_DOWNLOADED`, when set, also caps reads from S3.
- `ComponentRevision::addFile(..., $location)`: an S3 upload, and any upload replacing a file, waits in `dir_temp` (a
  failed upload or save never overwrites the file it replaces; a local replacement moves into place once its record is
  saved); the key needs the row id, so a replaced file is uploaded before any write and a new row is inserted
  first and deleted by hand if the upload fails (never rely on rollback: nested in a caller's transaction it does
  nothing, which is how the tests run; `moveFileStorage()` puts the record back by hand for the same reason). S3 files have no local
  copy and no `ecm_files` entry. `moveFileStorage()` (right `storage manage`, released revisions too: content unchanged;
  local→S3 re-checks the SHA-256 first, S3→local downloads and checks it; event `AC_DESIGNTRACE_FILE_STORAGE`).
  `deleteFile()`, `renameFile()`, `verifyFiles()` (S3: HEAD size, `missing`, `changed`, `error` when unreachable) and
  `delete()` (objects deleted after commit, failures logged) know both.
- Downloads of S3 files never pass through Dolibarr (Kye's choice): `DesignTraceS3Client::presignGet()` (SigV4 query
  string, tested against AWS's presigned example, response-content-type/-disposition/-cache-control signed in, at most
  7 days) via `DesignTraceStorage::getDownloadUrl()` (lifetime `DESIGNTRACE_LINK_TTL`, default 300 s).
  `DesignTraceClientAccess::getPresignedUrl()` returns the URL, null for a file on disk, false when S3 is unusable (503);
  after the usual access checks and logging, `redirectToStorage()` answers 307 with the `X-Content-SHA256`/`X-DesignTrace-*`
  headers and `X-DesignTrace-Storage: s3`: API `/content` (customer and staff), the Web portal, `public/download.php`
  and `revisionfile_download.php` (staff, core `document.php` only serves files on disk). API `/link` returns the
  presigned URL itself (`storage: s3`), logged when given. Files on disk are streamed as before.
  `DesignTraceStorage::getReadablePath()` (cached copy in `dir_temp/s3cache/{id}-{sha256}`, SHA-checked) is left for
  internal reads (moving storage).
- Files tab: Storage column (select with the right, when S3 is set up), location on upload (with the right; others get
  the default). Tests use `DesignTraceStorage::$client` = an in-memory fake (`StorageTest`).

## Production jobs (all 7 phases built: data, pages, creation, stock, routes, shop floor, costing, machine queue, progress)

Spec section "Production jobs (MO extension)". Rights `job read/write/delete/attempt/cancel/billinvoice` (21021781-86);
`storage manage` is 21021791.

- `Job` (`class/job.class.php`, `llx_designtrace_job`): `job_type` 1 order (needs a validated order, takes its customer and
  project) / 2 internal / 3 prototype / 4 rework (needs a ticket, `billable` 0 = warranty; only rework can be warranty),
  `stock_in` + `fk_warehouse`, `fk_source_job`. Draft `(PROVn)` → Ready (`setReady()`: every output has a step and a usable
  revision; numbered `JOB-0001` by `mod_job_standard`, or a mask of your own with `mod_job_advanced`
  (`DESIGNTRACE_JOB_ADVANCED_MASK`, `{cccc}` = the job's customer), setting `DESIGNTRACE_JOB_ADDON`) → In progress (`start()`, also by
  starting a step or recording an attempt) → Done (`setDone()`: good qty >= qty on every output; `reopen()` back) → Closed;
  Cancelled from Draft/Ready/In progress. Only drafts are deleted. Never `origin` as a field name (core uses it).
- Parts (`class/joblines.class.php`, changed only through `Job`): `JobOutput` (kind 1 order line of the job's order, qty from
  the line / 2 revision + qty / 3 product or label; `qty_good` = good of the last non-skipped step, `qty_scrap` = all steps,
  `recomputeOutput()`), dependencies `llx_designtrace_joboutput_dep` (no cycles; a step cannot start or record while an
  output it waits on is incomplete), `JobStep` (type print/machine/post-process/paint/assemble/QC, `fk_resource`, planned
  minutes, status to do/doing/done/skipped), `JobMaterial` (product, qty per run in the stock unit, serial, reserve),
  `JobAttempt` (num, result success/failed/partial, % complete, good/scrap, machine minutes, failure reason code from
  `JobAttempt::FAILURE_REASONS`, required unless success; failed = 0 good). No attempt on a done or skipped step;
  `recordAttempt()` locks the step row (`FOR UPDATE`) while it takes the next attempt number. Stock-in movement labels
  keep the real output name (`getOutputLabel(..., false)`).
- Jobs from a quote (`class/jobquote.class.php` `DesignTraceJobQuote`): an order job with `fk_propal` and no order yet;
  outputs of kind 4 quote line (`joboutput.fk_propaldet`). It stays a draft: `setReady()` refuses an order job without
  a validated order (button disabled with the reason). On `ORDER_CREATE` from the quote (trigger, never blocks the
  order) `moveToOrder()` sets `fk_commande` and turns quote-line outputs into order-line outputs (`matchLines()`: by
  position when both have as many lines, as Dolibarr copies them, else by product and qty; unmatched ones become product
  outputs with their label, in `$warnings`). An order not made from the quote (same customer, draft/validated/in
  progress) is attached by hand: "Attach an order" on the job card (`attachOrder()`, `fetchAttachableOrders()`; lines matched by
  product and qty only, never by position). Both go
  through `moveJob()`, which undoes its output changes by hand if anything fails. `fk_propal` is kept. Copy and reorder source work on quote jobs too
  (`copyOutputs()` matches quote lines; `findReorderSource()` follows a reorder quote back to the original order's job).
  Quote and order cards list their jobs (`designtraceDocumentJobRows()`). Tests: `JobQuoteTest`.
- Revisions: Released only, prototype jobs also Draft/In review (`checkRevision()`).
- Confidential designs: `Job::isRevisionHidden()` (Design::userCanSee via revision → component → design);
  `getOutputLabel($output, $forUser)` shows "Confidential part" to users who cannot see the design (null = the current
  user, `false` = the real label, for stored data and the customer's own progress); the card hides the revision link,
  quote "Last job cost" rows skip them, and `addOutput()` refuses such a revision for that user. The job card refuses a
  job of another entity.
- Pages (1b): `job_list.php` (filters, open jobs by default), `job_card.php` (Module Builder add/edit/delete through
  `actions_addupdatedelete.inc.php` only; workflow and parts through `designtraceDoJobActions()`), blocks in
  `lib/designtrace_job.lib.php` (`designtracePrintJobOutputs()`: outputs with progress and dependencies, route, planned
  materials, attempts, add forms; each open step has an edit link (`action=editstep`, `Job::updateStep()`: label, planned
  machine and labour minutes, labour and machine time services; machine only while to do; done/skipped steps are
  history); under each step's machine both its prices (`getStepMachinePrices()`: hourly rate = cost, service at the
  customer's price = charged), a missing one flagged with a link to the machine's card; machines through the Resource module when enabled; revisions entered by ref). Left menu
  Production jobs. Tests: `JobTest` (class), `JobCardTest` (blocks).
- Created by hand (1c): "Production job" on validated/in-progress order cards, on draft/validated/signed quote cards,
  and "Rework job" on ticket cards (hook `addMoreActionsButtons`, `addJobButton()`), "Make it" / "Test print" on revision cards (internal job once released,
  prototype before; `Job::$create_from_revision` adds it as the first output, the job is deleted by hand if that fails).
- Stock (phase 2, `class/jobstock.class.php` `DesignTraceJobStock`, table `llx_designtrace_jobconsumption`):
  `recordAttempt()` plans first (`planAttempt()`: nothing written when it cannot post) then posts each planned material
  of the step: used (success, partial) or plan × % complete as waste (failed); `$data['materials'][id]` overrides qty and
  lot/serial. Goods move through core `MouvementStock::livraison()` from the job's `fk_warehouse` (required), origin
  `job@designtrace`, label "JOB-… · step · attempt n [· waste: reason]", inventory code = job ref, cost = PMP; services
  and installs without Stock are recorded without movement. Lot-tracked products: given lot, else oldest lots first
  (`fetchLots()`, one movement per lot); serial products one movement per serial; `serial_required` needs the serial.
  Reservations are live, not stored (`getReservedQty()`: reserve materials × parts still to make on open jobs), so
  cancelling or finishing releases them; Ready warns when the warehouse cannot cover them (`checkReservations()`).
  Done with `stock_in` receives good − `qty_stocked` per output (its product, else its component's; lot = job ref;
  serial products and outputs without a stock product are skipped with a warning). `getSummary()`: planned (qty per run
  × attempts) vs used / waste and their cost; shown under the outputs. CI enables Stock, Shipments, Suppliers and Lots.
  Tests: `JobStockTest`.
- Routes (phase 3, `class/jobroute.class.php` `DesignTraceJobRoute`, tables `llx_designtrace_jobtemplate`, `_jobtemplatestep`,
  `_jobtemplatematerial`): templates saved from an output's route ("Save route as template") and appended to an output
  ("Apply template"), managed on `job_template_list.php` (switch off, delete; jobs keep their steps). `copyFrom()`: an empty
  job first takes the source's outputs (order lines matched to this order's lines by product, revisions no longer usable
  dropped with a warning) and dependencies, then each output without steps takes the route of its match (same revision,
  same component, same product, same label; each used once); sets `fk_source_job`. `Job::$copy_from_job` (create form
  "Copy from job") and reorders: `findReorderSource()` follows original order → reorder quote → this order to the original
  order's Done/Closed job. `expandAssembly()` (checkbox on Add output, button on assembly outputs): an output per Uses child
  that is not bought (qty × link qty, the assembly waits on it, recursive), bought children with a product as reserved
  materials of an Assemble step (added when missing), bought ones without a product as warnings. Tests: `JobRouteTest`.
- Shop floor (phase 4, `shopfloor.php`, `lib/designtrace_shopfloor.lib.php`, `css/shopfloor.css`, `js/shopfloor.js`): a phone
  page with its own layout (`top_htmlhead()`, no menus, messages printed inline). Queue (`designtraceShopfloorQueue()`):
  on Ready/In progress jobs the steps being done, then the first to-do step of each output, flagged when the output waits
  on another; machine filter. Step view: big Start/Finish/Skip (Start hidden while waiting), materials with stock, the
  attempt form (result buttons, good prefilled with what this step still lacks, minutes from the plan, materials and lots
  folded, photos with `capture`), attempts made. Job view lists every step. Actions are POSTs handled by
  `designtraceDoShopfloorActions()`, which redirect back. Left menu "Shop floor", button on open job cards.
- Attempt photos: `Job::addAttemptPhoto()` (pictures only, checked with `getimagesize()`, at most 10 per attempt) in
  `documents/designtrace/job/<ref>/photos/a<attempt id>-<name>`, listed by `fetchAttemptPhotos()`, served by
  `job_photo.php` (job read right, `getPhotoPath()` refuses other names); thumbnails on the shop floor and the job card.
  Tests: `ShopfloorTest`.
- Costing (phase 5, `class/jobcost.class.php` `DesignTraceJobCost`, `lib/designtrace_jobcost.lib.php`, table
  `llx_designtrace_jobcharge`): cost = material used + wasted (consumption `unit_cost`, the PMP when posted) + machine
  minutes (attempt's, else the step's plan) × the machine's hourly rate (Resource extrafield `designtrace_hourly_rate`,
  created on activation when Resource is on; CI enables it). Per output (`getUnitCosts()`); CAD time of the designs shown
  alongside, never added. Billable = order jobs and non-warranty rework with a customer; revenue = `total_ht` of the order
  lines it makes (a line made by several non-cancelled jobs is shared first come: each output takes what is left of
  the line's qty, so a remake earns nothing) + approved extra. Bill extra (`getSuggestedCharges()`, computed live): per material, used + waste above
  qty per run × runs not failed; per machine, minutes above planned × runs not failed; minus what was already approved or
  dismissed (rows in `jobcharge`). Approve and dismiss lock the job row (`SELECT ... FOR UPDATE`) before reading the
  overrun, so a double submit cannot bill twice. `isRateFieldMissing()` warns on the cost block and the machine queue
  when Resource was turned on after DesignTrace. `approveCharge()` (rights `job billinvoice` + `facture creer`, qty at most the
  overrun, price editable: the material's sale price for the customer (price level) else PMP, machine service else
  rate per hour) adds a line to the draft invoice an earlier
  charge went to, else a draft invoice linked to the order, else a new one linked to the order/ticket; `dismissCharge()`.
  Block on the job card (drafts too). **Machine time charged with a service**: Resource extrafield
  `designtrace_billing_service` (a service product, its price per hour; created on activation) is the machine's default
  service; a step can pick its own (`jobstep.fk_machine_service`, step add/edit forms, kept in templates; e.g. an
  engineering-grade print rate). Charge per (machine, service), key `machineKey()` `m:<rid>:<sid>` (labour `l:<sid>`,
  both stored in `jobdocline.chargekey`; older lines get theirs from `fk_resource`, `docLineKey()`): planned minutes ×
  max(1, runs not failed) × that price for the job's customer (`getMachineCharges()`,
  `applyCustomerPrices()`: `Product::getSellPrice()`), while its hourly rate stays the cost; revenue counts it only once
  its line is on the order (that line as it stands); bill extra is per (machine, service) (`fetchMachineTime()['services']`, `chargeKey($kind, $id, $serviceid)`), at that service's price.
  "Add machine time to <ref>" (`syncMachineLines()`, job write + quote/order create, draft documents only) adds a
  service line per machine to the job's order, else its quote, updates its hours and text, and deletes the lines of
  machines no longer charged (step moved, skipped, plan or service removed); lines are mapped in
  `llx_designtrace_jobdocline` and follow the job from the quote to the order (`moveMachineLines()`, only onto an order
  line of the same service).
  **Labour**: step `labour_minutes` (planned hands-on minutes per run, any step type) and `fk_labour_service` (a Dolibarr
  service, picked on the step form; empty = the default `DESIGNTRACE_LABOUR_SERVICE`, picked in the setup; an old
  reference value still resolves; `addStep()` refuses anything but a service of the entity), both kept in route
  templates; attempt `labour_minutes` (actual; empty = the plan). Cost = minutes × the service's **cost price**, else the
  recording user's hourly rate (core `user.thm`), else `DESIGNTRACE_LABOUR_RATE` (`resolveLabour()`), **frozen on the
  attempt** when recorded (`jobattempt.fk_labour_service`, `labour_rate`; older attempts without them are costed live); in `getCost()` (`labour`, `labour_minutes`, `labour_services` per service,
  per output). Charged at the service's **sale price for the customer** (price level, customer prices): `getTimeCharges()` =
  machine charges + one entry per labour service under `labourKey()` (minus the service id, also `jobdocline.fk_resource`),
  so "Add machine and labour time" puts one line per labour service. No bill extra for labour overruns.
  **Estimate** (`getEstimate()`, block "Estimate and suggested price" on billable jobs, drafts included): per step, planned
  materials at PMP else cost price, machine minutes at the hourly rate, labour minutes at each step's labour service cost price (else the fallback rate), × expected
  runs 1 / (1 − the machine's failure rate over 12 months, `fetchEstimatorStats()`, capped at 0.9); the extra is the failure
  allowance. Price: machine/labour time at their services and materials at their sale price, all for the customer
  (`applyCustomerPrices()`: price levels, customer prices; time left out when already on its own line of the job's
  document, `separate`); anything without a price (material not for sale, machine/labour without a service) at cost +
  `DESIGNTRACE_JOB_MARKUP` %. Kye's Dolibarr uses price levels (multiprices). "Set on <ref>" (`applySuggestedPrice()`, draft
  quote/order, job write + create right) puts the unit price on the output's quote/order line, keeping everything else.
  Settings under "Production jobs: labour and pricing". Quote cards show "Last job cost" per linked revision (`getLastUnitCost()`: last
  Done/Closed job with good parts of it). Tests: `JobCostTest`.
- Machine queue (phase 6, `machine_queue.php`, `class/jobqueue.class.php` `DesignTraceJobQueue`,
  `lib/designtrace_jobqueue.lib.php`, `js/machinequeue.js`, `css/machinequeue.css`, column `jobstep.queue_position`):
  `fetchBoard()` = a column per resource (plus "No machine", key 0) of to-do/doing steps of Ready/In progress jobs; doing
  first, then `queue_position` (unset after, oldest Ready job first). A step whose output waits on another, or that is not
  its output's first unfinished step, is listed apart as waiting. Drag and drop posts the dropped column's order
  (`action=reorder&ajax=1`, JSON) to `reorder()` (right `job write`): named steps get positions 10, 20..., the rest keep
  their order after; a step dropped on another machine moves there (not once started). Arrow buttons (`move()`) for touch
  and no-JS. The shop floor's "Up next" follows `queue_position`. Left menu "Machine queue". Tests: `JobQueueTest`.
- Customer progress and estimator stats (phase 7, `class/jobprogress.class.php` `DesignTraceJobProgress`):
  `fetchOrderProgress()` = the order's jobs (Ready, In progress, Done/Closed; never drafts or cancelled), each output with
  a customer label (order line's product label, else line label/description, else component label/output label), qty,
  qty_done, complete, current step and its steps (`done`/`current`/`upcoming`, skipped left out). Steps only: no costs,
  attempts, failures or machines. In `DesignTraceCustomerPortal::fetchDocuments()` as `progress` on orders (an order with
  jobs is listed even without design files), the API's documents (`progress`) and `GET customers/{socid}/orders/{orderid}/progress`,
  and the Web portal's Design files page (`printProgress()`). `fetchEstimatorStats()` → `GET staff/estimator-stats[?from&to]`
  (right `job read`): per material failure rate and use over plan (used + waste vs qty per run × runs not failed), per
  machine failure rate, minutes over plan, rate, cost and cost per good hour. Documented in `API.md`. Tests: `JobProgressTest`.

## Module Builder pitfalls (24.0.2)

New objects can be generated without the GUI by POSTing Module Builder's `initobject` form
(see git history). After generating, always:

- Fix the parse error from "No generate lines": it leaves the tail of the nested lines block
  (an orphan `}`) after `dol_get_fiche_end()` in `*_card.php`.
- Set `$enablepermissioncheck = 1` in every page: by default rights are only checked when
  `DESIGNTRACE_ENABLE_PERMISSION_CHECK` is set, i.e. anyone logged in can do anything.
  Also uncomment the `$user->socid > 0` guard.
- Edit `$fields` and the SQL files by hand together (no amount/qty; ref `default` `(PROV)`
  if numbered on validation; status `visible` 2 so it is not on the create form).
- Fix `\file` headers (`designtracefoo.php` → `designtrace/foo.php`), menu titles (use lang
  keys) and the setup page's `includerefgeneration` flag.
- Fix `validate()`'s `ecm_files` updates: it uses `design/REF` but the index stores
  `designtrace/design/REF` (relative to the data root), and make `delete()` remove the
  documents folder (refs are reused after a delete).
- On/off settings in the generated setup page delete the constant when switched off, so a
  setting that is on by default must be stored negated with `fieldParams['revertonoff']`.
- Without multicompany, `entity` fields are disabled and not fetched: use
  `empty($object->entity) ? $conf->entity : $object->entity`.
- Core objects with a `$module` (BOM...) are stored in `element_element` as `module_element`
  (`bom_bom`); their `entity` is not fetched without multicompany either.
- Module parts (hooks, tpl, triggers) are only registered on activation. Deactivate and activate
  in **separate** PHP processes: in one process `$conf` still says enabled and
  `activateModule()` silently does nothing.
- Re-run module activation to create tables and rights; `modDesignTrace` is reachable via
  `activateModule('modDesignTrace')` from the CLI.
- `createCommon()` writes an empty `date_creation` back as a DB string; `updateCommon()` on the
  same instance then shifts it by the UTC offset. Our `create()` methods set `dol_now()` first.
- `dol_get_fiche_head(..., $dragdropfile = 1)` (generated cards) never worked for module
  objects and, forced, uploads to `designtrace/<REF>/`: it is off on all pages.
- REST API: Restler derives the route from the class name, and `api/index.php` looks for class
  `<Module>Api` then `<Module>`; `DesignTraceApi` would be routed at `/designtraceapi/`. Hence
  class `DesignTrace`.
- Web portal: `Context::getControllerUrl()` returns a raw URL; print it with
  `dolPrintHTMLForAttributeUrl()` (`dolPrintHTMLForAttribute()` double-encodes `&`).
- Generating a new object rewrites the PERMISSIONS block from the whole file: it duplicated the
  custom rights placed after the block with wrong ids. Diff `modDesignTrace.class.php` after every
  generation and restore the block.
- A ref field with `'default' => '(PROV)'` makes `createCommon()` set `$this->ref = '(PROVn)'` even
  when a real number was stored: drop the default for objects numbered at creation.
- When copying a page header, keep the `@var` docblock closed (`*/`): an unclosed one silently
  comments out the access checks below it.
- `$a->add_object_linked($type, $id)` stores `$type/$id` as the **source** and `$a` as the target
  (e.g. `$revision->add_object_linked('propal', $quoteid)` = quote → revision).
- Restler: an endpoint whose only body parameter is optional gets the whole body in it (`{}` →
  400 "Invalid value"); take `$request_data` (array) instead, as reorder does.
- `SocieteAccount::create()` ignores `pass_crypted` (portal test accounts need it set by SQL with
  `dol_hash()`); `createFromClone()` returns the new object, not an id.
- Fields with `'alwayseditable' => '1'` are shown raw on the card (inline edit): codes instead of
  labels for selects. Only use it for text.

## Tests, releases

- PHPUnit 10.5 (dev-only, `composer install` at the repo root) in `designtrace/test/phpunit/`, run
  with `su -s /bin/sh www-data -c "php designtrace/test/phpunit/run-tests.php"` (not
  `vendor/bin/phpunit`: Dolibarr must be loaded in the global scope first). Tests extend
  `DesignTraceTestCase`: one rolled-back transaction per test, new document folders deleted,
  `setConst()` for settings, fixture helpers (`newCustomerScenario()` builds the portal case).
  Add or update tests with every feature or fix.
- `.github/workflows/ci.yml`: PHP 8.1-8.3 lint, the suite on Dolibarr 24.0.2 + MariaDB 11.4
  (`.github/ci/`), and on `main` semantic-release (`.releaserc.json`, Node tooling in
  `package.json`, never shipped): tag `vX.Y.Z` + GitHub release with `module_designtrace-X.Y.Z.zip`
  (`.github/scripts/package.php <version> [outdir] [notes]`: git-tracked files of `designtrace/`
  minus test, build, `.tx`, AGENTS.md, modulebuilder.txt; `$this->version` and the release notes
  on top of ChangeLog.md are set **in the zip only**). Nothing is committed back to main (Kye's
  choice): the repo's `$this->version` stays `'development'`. Versions start after tag `v0.1.0`.
- `designtrace/AGENTS.md` is Dolibarr's Module Builder template; where it disagrees with this file
  (committing, tests), this file and Kye's instructions win.

## Conventions

- Use `$user->hasRight()` and `isModEnabled()`, never `$user->rights->…` or
  `$conf->module->enabled` (deprecated in 23).
- Filters through Dolibarr APIs use Universal Search Syntax.
- Commit messages: **Conventional Commits** (they drive the release version): `feat:` new
  behaviour, `fix:` bug fix, `docs:`/`test:`/`ci:`/`chore:`/`refactor:` no release, optional scope
  (`fix(cadtime): ...`); `!` or a `BREAKING CHANGE:` footer only for a real break (it jumps to the
  next major, 1.0.0 from 0.x). Short imperative subject, body explaining why.
