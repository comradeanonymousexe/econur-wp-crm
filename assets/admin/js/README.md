# Optional: Chart.js for the CRM dashboard charts

The dashboard **stat cards work without any JS**. The two bar charts ("Orders by
product", "Orders by size") light up only if `chart.min.js` is present in this
folder — kept optional so the plugin ships with zero bundled third-party code.

Chart.js is free/open-source (MIT). To enable the charts, drop the file here:

```
econur-crm/assets/admin/js/chart.min.js
```

Get it any of these ways:

```bash
# npm (then copy the UMD build):
npm pack chart.js
# unpack; copy dist/chart.umd.js  ->  chart.min.js

# or download the v4 UMD build from the official CDN and save it as chart.min.js
#   https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js
```

Admin-only, so it never touches the customer-facing performance budget.
