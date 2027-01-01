# Lakeview for Filament

A Filament form field and table column that connect a record in a developer's application to a **Video** in Lakeview. These terms mean what Lakeview's own glossary says under the same names: **Video**, **Source**, **Folder**, **Upload Session**, **Search listing** (the switch "Show in search results", `search_listing` in the API) and **Search markup** (`search_markup` in the API).

## Language

**Attached Video**:
The **Video** that a record points to by its ID. The same Video can be attached to many records.
_Avoid_: Linked video, embedded video, media

**Detach**:
To take the **Attached Video** off a record. The Video stays in Lakeview. The button in the form says "Remove".
_Avoid_: Delete (only Lakeview deletes a Video)

**Unattached Upload**:
A **Video** that an editor uploaded in a form that was never saved. It stays in Lakeview, and no record points to it.
_Avoid_: Orphan, temporary upload

**Status Copy**:
The application's own record of the last known status, poster and Search markup of an **Attached Video**. Lakeview's status is the true one, and the copy can be slightly out of date.
_Avoid_: Cache, sync

**Unfinished Upload**:
An upload that stopped before Lakeview had the whole file, so there is no **Video** yet. The editor can resume it with the same file, or discard it.
_Avoid_: Failed upload, draft, **Unattached Upload** (that one is complete)

**Sitemap Page**:
A public page of the application that shows an **Attached Video**: a record, and the address of its page. The developer gives them with `VideoSitemap::pages()`, one call for each kind of record. The video sitemap lists a Sitemap Page when its Video has Search markup.
_Avoid_: Sitemap entry, URL
