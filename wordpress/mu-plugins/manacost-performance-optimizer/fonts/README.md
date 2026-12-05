# Homepage static font faces

Official, unmodified WOFF2 from the [Google Fonts CSS API](https://fonts.googleapis.com/css2?family=Merriweather:wght@300&family=Open+Sans:wght@400&display=swap). The Latin and Cyrillic faces match the versions, glyph coverage and advance widths of the corresponding variable faces served by WP Rocket. These two weights were used on the current homepage, below the mobile first screen. Open Sans uses the static face only below 768 px. Wider layouts already need its variable file for multiple weights, so they keep sharing it. Other weights, script ranges, the original hosted stylesheet, and its no-JS fallback are unchanged.

`home.css` is used only as late inline CSS in eligible anonymous front pages.
`__FONT_BASE__` is replaced with the site's own content path. Keep the original
font CSS present for fallback. On a typography update, review the currently
negotiated variants and refresh matching WOFF2 URLs, ranges, names and hashes
together. Roll back via `MANACOST_HOME_COMPACT_FONTS_ENABLED=false`, then expire
the cached homepage in the existing delivery pipeline.

The copyright and SIL Open Font License 1.1 texts are included next to the files.

| File | Source | SHA-256 |
| --- | --- | --- |
| `merriweather-300-cyrillic-v33.woff2` | [Original WOFF2](https://fonts.gstatic.com/s/merriweather/v33/u-4D0qyriQwlOrhSvowK_l5UcA6zuSYEqOzpPe3HOZJ5eX1WtLaQwmYiScCmDxhtNOKl8yDrgCcaEF31GvU.woff2) | `c36c6aa9d1d3954444bd63e5e8feffbf46df5d6fb34af7b1082038e723d94608` |
| `merriweather-300-latin-v33.woff2` | [Original WOFF2](https://fonts.gstatic.com/s/merriweather/v33/u-4D0qyriQwlOrhSvowK_l5UcA6zuSYEqOzpPe3HOZJ5eX1WtLaQwmYiScCmDxhtNOKl8yDrgCcaFF31.woff2) | `812f07132c1c43e195da96f7cfaddeb6843722e8a9c429280e4dc2c492162533` |
| `open-sans-400-cyrillic-v44.woff2` | [Original WOFF2](https://fonts.gstatic.com/s/opensans/v44/memSYaGs126MiZpBA-UvWbX2vVnXBbObj2OVZyOOSr4dVJWUgsjZ0B4kaVIGxA.woff2) | `dbb0be746ac930892a1f0303d33f4cca4520120d2699ecadf34efeb6dd52a7f4` |
| `open-sans-400-latin-v44.woff2` | [Original WOFF2](https://fonts.gstatic.com/s/opensans/v44/memSYaGs126MiZpBA-UvWbX2vVnXBbObj2OVZyOOSr4dVJWUgsjZ0B4gaVI.woff2) | `0e44026ad31376af1b56593cd4acb4f353f8e8789c51759e18f64578e4ef296a` |
