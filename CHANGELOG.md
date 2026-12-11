# @prc/email-builder

## 1.9.0

### Minor Changes

- 645d87b: Shared DataViews lists can now offer the DataViews "Activity" layout: a timeline of items with the title, an optional description line, and the visible fields underneath. A list opts in with an `activity` entry in its list config (`true`, or `array( 'descriptionField' => '<field id>' )`). All Posts and email Campaigns turn it on; Campaigns shows the subject line under each title. The chosen layout is saved with the rest of the list appearance, and a `layout=<type>` query arg opens a list in that layout. A saved layout that a list does not offer falls back to the default.

### Patch Changes

- c4ed0fa: Admin lists, data forms, and settings screens now run on DataViews 22.1, the version that ships with Gutenberg 24.5. Row and bulk actions in admin lists show text labels such as "Edit" and "Move to trash" instead of icons.
- f744a69: The Contacts, Charts, Chart Templates, and Email (Campaigns, Transactional, Audiences) DataViews lists now declare their fields once in PHP through the shell's Entity Fields bridge. Labels, filter options, and sort settings come from PHP. Renders and value getters come from the chart and email field modules; Contacts needs no module. The duplicated gender, chart type, and send status options in the list boot data are gone.
- Updated dependencies [c4ed0fa]
    - @prc/components@1.3.5

## 1.6.3

### Patch Changes

- 867486e: The post publish pipeline now comes from `plugins/prc-shared/primitives/` instead of the `prc-post-publish-pipeline` plugin. These plugins no longer list that plugin in `Requires Plugins`. Publish, update, unpublish, and trash hooks fire the same way as before. The mu-plugin loader boots the pipeline once, so PRC Shared now runs it on the platform.
- 1d96db5: These plugins now require the renamed PRC Shared plugin, `prc-shared`, instead of `prc-scripts`.
- f8730c1: PRC Shared now loads the shared PRC primitives library for every PRC plugin when the plugins run outside PRC Platform. Plugins no longer bundle their own copy, so standalone installs need PRC Shared active.
