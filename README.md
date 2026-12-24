ArticleNotice
=============

ArticleNotice is a Joomla plugin that automatically sends email notifications to
registered users whenever a new article is published. Each notification includes
a link to read the full article and a secure, personalized unsubscribe link,
allowing users to easily opt out of future notifications without logging into
the website.

Content
-------
- plg_system_articlenotice: sends notifications upon publication.
- plg_user_articlenotice: manages subscription preferences within the user profile.

Compatibility
-------------
- Joomla 5.x and Joomla 6.x.
- PHP 8.1 or higher.
- MySQL/MariaDB and PostgreSQL databases.

Languages
---------
English, French, German, Spanish, Italian, Portuguese.

User Preferences
----------------
Explicit preferences are stored in the `#__user_profiles` table under the key
`articlenotice.enabled`. A value of 1 indicates subscribed; 0 indicates unsubscribed.

In the settings for the "System - ArticleNotice" plugin, the administrator
can define the default behavior for users who have not yet set a preference:
- Subscribed (default value).
- Unsubscribed.

This setting applies to both existing accounts (that lack a saved preference)
and new accounts. An existing, explicitly saved preference takes precedence;
furthermore, saving a profile without submitting this field will not overwrite
an already established preference.

Unsubscribing from Email
-----------------------
Every email includes a personal unsubscribe link. This link is cryptographically
signed using the Joomla site secret and the account ID, no login is required.
Using this link explicitly sets the `articlenotice.enabled` value to 0 in the
user's profile, ensuring that no further notifications are sent to that account.

Installation
------------
Go to the menu System > Extensions
Click the "Install Extensions" button
Select the zip package from your computer
Joomla will install the "Notifications for new articles" user plugin
and the "Notifications for new articles" system plugin
Click the "Manage Extensions" button
Filter the displayed extensions by entering "Notifications for new articles"
Enable both "Notifications for new articles" plugins
Go to the menu System > Plugins
Click on the "Notifications for new articles" system plugin
Select the categories to monitor and save your changes
If none are selected, all of them are monitored

Database
--------
The tables #__articlenotice_sent and #__articlenotice_legacy_articles are created
during the installation of the System plugin. Upon installation, all existing
articles are recorded in the legacy table and excluded from notifications.
SQL scripts specific to MySQL and PostgreSQL are provided. Notification
serialization uses MySQL named locks or PostgreSQL advisory locks,
depending on the active driver.

Creating the package
--------------------
Compress the plg_system_articlenotice folder into a zip file
Compress the plg_user_articlenotice folder into a zip file
Place both zip files into the pkg_articlenotice folder
Compress the pkg_articlenotice folder into a zip file
