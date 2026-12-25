# HR onboarding and analytics

Two systems, one path. The onboarding system (`packrs-onboarding-funnel`) holds applicants and
the forms they fill in. This app holds staff. A finished joining form crosses from one to the
other, and a person here decides whether it becomes a staff member.

## The path

1. Somebody applies through a hiring link.
2. The team moves them to Hired. Their private joining link is made by itself: it works once and
   for seven days.
3. They fill in the form. The onboarding system sends the photos and then the form here, signed,
   and deletes its own copy after this app has said it holds everything.
4. The form waits under HR, Onboarding. Whoever may add staff opens it with their PIN, checks it
   and approves or turns it down.
5. Approving makes an active staff member with no login. Turning down deletes what they wrote and
   their photos.

## Connecting the two (once, by a company admin)

The live onboarding system runs on this server, so it is one form here: HR, Onboarding, Set it up.
Choose the email and password for signing in there and give your PIN. That makes the admin's
sign-in and the connection together. The same form sets a new password later.

How it is trusted: `deploy-onboarding.sh` writes `storage/app/private/onboarding-set-up.json` on every
deploy, with a key that only this server has (`SETUP_KEY` in the onboarding app's `.env`). This app
signs `POST /api/set-up` with it (`OnboardingSetUp`), straight to the server and not through the
pages' host. A signature works once, for five minutes. The password is passed on and never saved or
logged here. Only one company can hold the connection. Everything asked after that goes straight to
the server too (`OnboardingSystem::ask`): sent out to the pages' host and back in, it was refused.

That system is https://onboarding.packrscourier.com.np, an application of its own on the same server.
`deploy-onboarding.sh` keeps a checkout beside this app, and the checkout puts each new version on
that site after a backup. Links and connections made under its earlier address keep working.

For an onboarding system anywhere else, or with no such file:

1. Here: HR, Onboarding, Connect by hand. Give the address the onboarding system shows under Settings, Packrs accounting, and your PIN.
2. Copy the code. It is shown once.
3. There: Settings, Packrs accounting. Paste it.

Connecting again makes a new key and ends the old one.

## How a request is trusted

Both sides sign with the key in the code: HMAC-SHA256 over the time, method, path and the hash of
the body, in `X-Packrs-Time` and `X-Packrs-Signature`, good for five minutes
(`OnboardingSystem::signature`). Sending the same form twice changes nothing.

| From onboarding to here | |
|---|---|
| `POST /api/hr-onboarding/{connection}/forms/{id}/files/{kind}` | one photo or PDF, as the body |
| `POST /api/hr-onboarding/{connection}/forms/{id}` | the form, after its photos |

| From here to onboarding, under `/api/hr-link` | |
|---|---|
| `GET /summary`, `GET /links` | totals, and where links stand |
| `POST /hiring-links`, `POST /joining-links` | make one |
| `POST /joining-links/{id}/decision` | approved or rejected |
| `GET /jobs`, `POST /jobs` | jobs, and posting one |
| `POST /jobs/{id}/ad` | what became of a job's ad |

## Where the private details are

- `staff_forms.details` is encrypted, and so is each photo, on the private disk.
- Lists carry the name, role, dates and state. Everything else comes from `open` and `files`, which
  need the `staff` add grant **and the reader's own PIN, checked on the server**. Five wrong PINs
  stop it for 15 minutes. Every opening is in the audit log.
- The analytics page has counts and totals. Pay needs the `salary` grant.

## The HR agent

Settings, Claude, issue a connector, "HR agent". It has seven tools and can never have others
(`HrAgentTools`): staff totals without names or pay, where links stand, jobs and their ads, post a
job, save how an ad stands, make a hiring link, make a joining link. The ones that change something
stay off until an admin presses Allow changes. It cannot open a form or approve anybody.

## Ads for jobs

Posting a job makes its form and link and marks an ad as waiting. The marketing agent reads the
waiting ones (`job_posts`), prepares each at Meta switched off, and saves what became of it
(`save_job_ad`). Neither system talks to Meta or can spend. A person switches an ad on.

## Figures

`HrAnalytics` says in its comments what each one counts. Hiring totals are read from the onboarding
system at most every ten minutes and kept, so the page still opens when it is away.
