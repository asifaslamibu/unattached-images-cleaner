# Unattached Images Cleaner

A WordPress plugin to find and permanently delete **unattached images** — media library files that aren't linked to any post or page.

## Features

- Lists all unattached images in a thumbnail grid under **Media → Unattached Cleaner**
- "Select all on page" checkbox + per-image checkboxes
- **Deep scan** mode: also hides images used as featured images or referenced by URL inside post content, so you don't accidentally delete in-use media
- Pagination (40 per page)
- JS confirmation before deletion + nonce + capability check
- Permanently removes files from disk via `wp_delete_attachment( $id, true )`

## Installation

1. Copy the `unattached-images-cleaner` folder into `wp-content/plugins/`
2. Activate **Unattached Images Cleaner** from the Plugins screen
3. Go to **Media → Unattached Cleaner**

Or zip the folder and upload it via **Plugins → Add New → Upload Plugin**.

## Usage

1. Open **Media → Unattached Cleaner**
2. Enable the **Deep scan** checkbox (recommended) to filter out images that are referenced in post content or used as featured images
3. Select the images you want to remove (or click "Select all on this page")
4. Click **Delete Selected Permanently** and confirm

## Safety notes

- Deletions are **permanent** — files are removed from disk and metadata is removed from the database. There is no trash.
- Always run a full backup first on production sites.
- The deep scan is best-effort: it catches featured images and direct URL references in `post_content`, but it cannot detect images referenced only inside page builder JSON, theme options, or custom tables. Inspect thumbnails before deleting.
- Only users with the `manage_options` capability (administrators by default) can see this screen or run deletions.

## Requirements

- WordPress 5.8+
- PHP 7.4+
