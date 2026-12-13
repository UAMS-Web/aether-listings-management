How to set up the Google Cloud resources that carry review notifications. The steps were performed in the Google Cloud console in December 2026. Defaults are those the console's forms showed then.

The add-on does not read these notifications yet: the pull command is planned in [#146](https://github.com/UAMS-Web/aether-listings-management/issues/146).

## Before you start

Use the Google Cloud project that owns the OAuth client the add-on signs in with. Google's [notification setup page](https://developers.google.com/my-business/content/notification-setup) states that from December 15, 2026, Business Profile stops delivering to topics that are not verified to belong to that project. To check, open **APIs & Services > Credentials** and confirm the client is listed.

## Enable the Pub/Sub API

Open **Pub/Sub > Topics**. In a project where the Cloud Pub/Sub API is off, opening this page enables it without asking.

## Create the topic

**Pub/Sub > Topics > Create topic.**

| Setting | Value used | Console default | Changed |
| --- | --- | --- | --- |
| Topic ID | `gbp-review-notifications` | empty | yes |
| Add a default subscription | off | on | yes |
| Use a schema | off | off | no |
| Enable ingestion | off | off | no |
| Enable message retention | off | off | no |
| Export message data to BigQuery | off | off | no |
| Backup message data to Cloud Storage | off | off | no |
| Transforms | none | none | no |
| Encryption | Google-managed key | Google-managed key | no |
| Tags | none | none | no |

Until a subscription exists, the console warns that messages published to the topic will be lost. Creating the subscription clears the cause.

## Let Business Profile publish to the topic

On the topic, choose **Add principal** in the Permissions panel.

| Setting | Value |
| --- | --- |
| New principal | `mybusiness-api-pubsub@system.gserviceaccount.com` |
| Role | Pub/Sub Publisher (on this topic only) |

The console reports that a policy change can take a few minutes to become active.

## Create the subscription

On the topic, choose **Create subscription**.

| Setting | Value used | Console default | Changed |
| --- | --- | --- | --- |
| Subscription ID | `aether-listings-management-reviews` | empty | yes |
| Delivery type | Pull | Pull | no |
| Transforms | none | none | no |
| Filter | none | none | no |
| Retry policy | Retry immediately | Retry immediately | no |
| Dead lettering | off | off | no |
| Exactly once delivery | off | off | no |
| Message ordering | off | off | no |
| Acknowledgement deadline | 10 seconds | 10 seconds | no |
| Message retention duration | 7 days | 7 days | no |
| Retain acknowledged messages | off | off | no |
| Expiration period | Never expire | after 31 days of inactivity | yes |
| Tags | none | none | no |

The expiration period is changed so that a pause in reading, or a long wait before the pull command is in use, does not delete the subscription.

## OAuth clients

Each place that signs in has its own client in the project, named for the application, the place and the type, such as `Listings Management - local (desktop)`. Renaming a client changes only its label.

A desktop client is enough for a server or a developer's computer: the add-on only exchanges a stored refresh token, and runs no browser sign-in of its own.

| Setting | Value used | Console default | Changed |
| --- | --- | --- | --- |
| Application type | Desktop app | none | yes |
| Name | `Listings Management - local (desktop)` | generated | yes |
| Use this client for an AI-powered agent | off | off | no |

Copy the secret when the client is created; the console does not show it again. A refresh token works only with the client that issued it, so a new client needs a new token, with the `https://www.googleapis.com/auth/business.manage` scope for listing sync. That scope has no read-only form.

## Reader credential

The reader signs in with a refresh token limited to the `https://www.googleapis.com/auth/pubsub` scope, separate from the listing sync token. An account that owns the project can pull from the subscription with no further grant; any other account needs the Pub/Sub Subscriber role on the subscription.

The scope allows whatever the signed-in account may do in Pub/Sub. For a server, an account holding only the Subscriber role on this one subscription keeps the token that narrow.

The console warns that the app is not verified when an account grants this scope.

## Check that the reader can pull

On the topic, open **Messages > Publish message** and publish one message with the body `test`. Then call `projects.subscriptions.pull` with the reader's access token, and `acknowledge` the message it returns.

## OAuth consent screen

Nothing is changed here. **Google Auth Platform > Audience** shows the publishing status (**In production**) and user type (**External**). Under the **Testing** status, Google expires refresh tokens after seven days.
