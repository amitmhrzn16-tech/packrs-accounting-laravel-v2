# App downloads

`packrs-accounting.apk` is the Android build, served straight from the web root
at `/downloads/packrs-accounting.apk`.

It lives here because the GitHub repo is private: release assets there return
404 to anyone not signed in as a collaborator, which is no use for handing an
install link to a rider on their phone.

The file is public to anyone with the URL. That is deliberate — it contains the
same frontend the website already serves, and no secrets — but it does mean the
link should be treated as "anyone can install this", not as access control.

Replace it on each release (same filename, so the link never changes) and note
the version in the release notes.
