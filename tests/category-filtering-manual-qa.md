# Category filtering manual QA

This checklist is for a WordPress test site with WooCommerce and Dokan active.

- [ ] Create a product category without checking **Service category**; verify its admin list column says **Product**.
- [ ] Create a category with **Service category** checked; verify its admin list column says **Service**.
- [ ] Use the category-list bulk actions to mark categories as service and product; verify the column updates.
- [ ] Edit/save both kinds of categories; verify the checkbox persists. Confirm invalid/missing nonce submissions do not alter the type.
- [ ] With filtering enabled, create/edit a store-vendor product in wp-admin and verify only product categories appear.
- [ ] Create/edit a service-vendor product in wp-admin and verify only service categories appear.
- [ ] Repeat product/service creation and editing in Dokan's frontend vendor dashboard.
- [ ] Attempt to submit a mismatched category through the editor/API; verify it is removed when filtering is enabled and retained when disabled.
- [ ] Verify product archive/shop and product-category dropdowns show product categories; the configured services listing page shows service categories.
- [ ] Verify unrelated term queries, blog archives, and the Products → Categories screen still show all categories.
- [ ] Save NS Dokan Services settings with the category checkbox both checked and unchecked; verify its value persists.
- [ ] Translate a service category with WPML and verify the category type is copied.
- [ ] Uninstall the plugin on a disposable test site and verify `_cds_category_type` term metadata is removed.
