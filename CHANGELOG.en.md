# Changelog

What is new for the people using this app. Older versions: https://github.com/ollimaz/leiterrunde_veranstaltungen/releases

## 0.0.60 – 2027-01-02

### Added

- **Regular meetups:** The new menu item is for what takes place again and again and needs no registration, for example a weekly group. Enter rhythm, time, place and age, and breaks such as holidays. Families see the next dates on the website, in the overview of all events.

### Changed

- **Dates have moved:** The dates of the team are now in the Leiterrunde app under "Dates", with invitations, answers, rooms and cars, and in your Nextcloud calendar. Your entries are taken over, and old links lead there.

### After the update

- Update the Leiterrunde app to 0.0.21 first, then this app. The website needs the plugin 3.24.0 for the meetups.

## 0.0.58 – 2027-01-02

### Added

- **Saved locations:** Under "Locations" you find every place you entered in an event so far, with a map, a search and everything that took place there. The search also looks through your notes and the names of the events.
- **Notes for the team:** Write down the contact, the price, the beds or what went well. Only the team sees them, they are never sent to the website.
- **First look, then add:** When you enter a location in an event, the app suggests saved ones, also if the spelling differs a little. If one looks similar, it asks before it adds another. Two entries for the same place can be merged.
- **Map with OpenStreetMap:** Search for an address or click on the map. It is free and needs no account.
- **Map for families:** The page of an event on the website shows address and map, if the location is on the map. You can switch that off for each location.

### After the update

- Update the plugin to 3.23.2 first, then the app. Your locations are already in the list, but not on the map yet: open one, "Edit", "Search on the map".
- Maps load their pictures from OpenStreetMap, which learns the IP address of whoever looks at one. On the website this only happens after a click. Please mention it in your privacy notice.

## 0.0.56 – 2027-01-01

### Added

- **Several roles per person:** In the team of an event, one person can be in charge, do first aid and be the medical person at the same time. Every name has a "Roles" button: tick, save, done. No more removing and adding again.
- **Your own roles:** Under "Settings → Team roles" you can add, rename, sort and remove roles, and decide which ones count as in charge. People keep a role that gets a new name.
- **People in charge on the website:** The page of an event names the people in charge. The others in the team only appear if you choose that for the event under "Team", and you can switch the names off there completely. The website only gets the names, no roles, numbers or addresses, and they disappear after the event.

### After the update

- Update the plugin to 3.22.0 first, then the app. The names of the people in charge then appear for all coming events within about 20 minutes. If somebody should not be named, change that in the team of the event before or afterwards.
- The roles you typed so far are already in the list. "Kitchen" becomes "Küche".

## 0.0.55 – 2027-01-01

### New

- **Names in the privacy notice fill themselves in:** write `{vorstand}` or `{datenschutz}` in the text, and the website shows the people who have that task in the current task list. The names only change when somebody saves a task or a person, and the website follows within about 15 minutes. The settings show which names appear and warn about placeholders nobody knows.
- **Email when the privacy notice changes:** after you change the text, the app offers an email to every family whose registration is still stored, also for past events. Each family gets one, and nothing is sent until you confirm. A new name from the task list never leads to an email.

### Changed

- **Bank account only in Nextcloud:** families see the account you chose for the event under "Settings → Prices and bank account". The account in the settings of the website is gone. If an event costs money and has no account, "Open items" says so, and no registration can be confirmed until you choose one. Families can still register, and automatic confirmations catch up afterwards.
- **Nextcloud tells the website about changes:** a changed or deleted registration or a new flyer is reported right away. Each message stays in a queue until the website confirms it, for up to a week. In return the website asks much less often.
- **Website diagnostics:** "Settings → Website diagnostics" shows what is waiting for the website, whether it confirmed the last messages, and what to do if it did not. "Send now" delivers everything right away.
- **Only from fixed addresses, if you want:** on the same page you can limit which IP addresses the website may call from, on top of the signature. This is off at first. The plugin has the same setting for calls from Nextcloud.

### After the update

- Please check "Open items" for events without a bank account. Plugin 3.21.0 keeps the old account of the website for current events until you choose one.
- The names need the app Leiterrunde 0.0.18 with a task list. The limit to fixed addresses needs 0.0.18, too.
- Fewer requests need plugin 3.21.0. With an older plugin everything keeps working as before.

## 0.0.51 – 2027-01-01

### New

- **Privacy notice in the app:** write the text under "Settings → Consent", just like the conditions of participation. The website shows it on its own page, and in the registration form it opens in a window at the privacy checkbox.
- Each registration remembers which version the family saw.

### After the update

- This needs plugin 3.20.0 and a page with the shortcode `[leiterrunde_datenschutz]`. If there is still a link for the privacy notice under "Settings → Consent", clear it: with a link, only the link counts.

## 0.0.50 – 2026-12-31

### New

- **Confidentiality note:** every email to families now says who it is meant for and what to do if it reached the wrong person. You can change the text under "Settings → Sender".
- **Reminder for the photos of the day:** while an event is running, its team gets a notification in Nextcloud every evening at 8 pm to upload the photos of the day. It opens the photo folder of the event.
- The reminder only comes if the event has a photo folder, and only to people in the team whose person is linked to a Nextcloud account and who can add files to that folder. You switch it off together with the other notifications: in the settings of Leiterrunde, "Send Nextcloud notification".

### After the update

- With plugin 3.19.0, the note is also in the emails from the website. The first email after a registration then also brings the conditions of participation as a PDF and the link to the privacy notice.

## 0.0.49 – 2026-12-31

### Changed

- **Photos: only ask whether they may be public.** The form now offers "Yes, also public" and "Only internal". It explains that you take photos for the registered families and the team.
- **No photos at all:** if a family objects, note "No" in the menu of the registration. Earlier answers with "No" stay and are still shown in the list.
- **Privacy: consent with every registration.** The checkbox is the last one before sending and is required. Please enter the link to your privacy notice under "Settings → Consent".
- If you wrote your own explanation about photos under "Settings → Consent", please check that it still fits.

### After the update

- With plugin 3.18.1, the conditions of participation open in a window above the form. The privacy checkbox without a privacy page also needs this version.

## 0.0.48 – 2026-12-31

### New

- **Consent with every registration:** for all events, the form now asks for the photo consent for each child, the privacy notice and the conditions of participation. If a family answers a question about health, for example about allergies, it also asks for consent to that.
- **Texts in one place:** under "Settings → Consent" you enter the conditions of participation, the privacy notice and the explanation about photos. An event can have its own conditions.
- **Conditions of participation on the website:** you write the text in the app. The shortcode `[leiterrunde_teilnahmebedingungen]` shows it on a page of your website, and the form shows the same text.
- **Inform families about a change:** after you change the conditions, the app offers to send an email. It goes to the families with a registration for a coming event, one email per family, and only after you confirm it. Families who registered with the new text do not get it.
- **Photos at a glance:** the list of registrations shows of whom you may take no photos or only show them internally, and you can filter by that. If a family changes its mind, note it in the menu of the registration.
- **Proof:** every registration shows when the family agreed and which text it saw.

### Changed

- **The photo consent you had so far moves:** the field disappears from templates, field sets and existing events, and the answers stay. Where the only choices were "yes" and "no", a "yes" counts as "Only internal", because it says nothing about publishing. The old answer is still shown in the registration.

### After the update

- Enter the conditions of participation. As long as they are missing, the form does not ask for them.
- The new questions need plugin 3.18.0 on the website. An older plugin only asks for the photo consent.

## 0.0.47 – 2026-12-31

### New

- **Confirmation emails follow their template:** if you change an email template, all upcoming events that use its text unchanged as their confirmation get the new text automatically. After saving, you see how many events that were. The website gets it with the next background sync, usually within 15 minutes.
- Events whose text you changed yourselves keep it. You can still take over the new text under "Settings → Take over from template".
- If the new text needs information that an event lacks, the app names those events right after saving.
- Events that still had an older text of the template before this update have to take over the new text once by hand.

## 0.0.46 – 2026-12-31

### New

- **Open items:** above the list of events, "Open items" opens an overview of all coming events, the next one first. It shows for each event which information is still missing and which timeline entries are overdue. "Fill in" leads straight to the right place.
- It checks the location, description, someone in charge in the team, the day plan if there are several days, price, places, registration deadline, age range, flyer and empty placeholders in the event's own confirmation email. Without registration on the website, the app does not ask for the price, places, deadline, age range and flyer.
- If an event does not need something, click "Not needed". You can take that back at any time.
- The missing information is also in the overview of the event.
- If the template has information that an event lacks, the list leads straight to "Take over from template".

## 0.0.45 – 2026-12-31

### New

- **Existing events take over new template values:** if you add something to a template, for example tags, a question or a deadline, existing events can now take it over too. In an event, open "Settings → Take over from template". What is missing in the event is already selected. What the event has on its own stays unless you choose it, and questions that only the event has are never removed.
- **All events at once:** "Settings → Event templates" tells you when existing events lack something from their template, and lists them on one page.
- An event without a template can get one this way later. Without a template, it can take over the standard registration fields.

## 0.0.44 – 2026-12-29

### New

- **Notification for changes in the timeline:** when someone adds, changes, completes or deletes an entry in the timeline of an event, the rest of its team gets a notification in Nextcloud. It says who changed what. This only happens while the event is running or if the entry is due within the next 3 days, so early planning stays quiet.
- There is one notification per event, a newer change replaces the older one. Only people in the team whose person is linked to a Nextcloud account get it, and never the one who made the change.
- You switch this off together with the other notifications: in the settings of Leiterrunde, "Send Nextcloud notification".

## 0.0.43 – 2026-12-29

### New

- **Notification for new registrations:** when a family registers on the website, the team of the event gets a notification in Nextcloud. It says whether the registration is confirmed, waiting for approval or on the waiting list.
- Only people in the team of the event whose person is linked to a Nextcloud account and who may see registrations get it. Registrations you enter by hand send none.
- You switch this off together with the other notifications: in the settings of Leiterrunde, "Send Nextcloud notification".

## 0.0.42 – 2026-12-29

### New

- **Tags in event templates:** under "Settings → Event templates" you now also choose the tags and the visibility on the website. New events from the template start with them, and you can still change them for each event. Existing events stay as they are.

## 0.0.41 – 2026-12-28

### New

- **Visibility on the website:** under "Settings → Website and flyer" you choose for each event whether the website shows it everywhere, only in lists with a certain tag, or not at all. Hiding an event keeps everything in Nextcloud, and registered families still get their emails.
- **Tags:** give an event the tag "minis", for example. The list `[leiterrunde_veranstaltungen schlagwort="minis"]` on the website then shows only events with this tag.
- **Switch off registration:** under "Settings → Registration" you can switch off registration on the website for an event, for example for a church service. The website then shows the event without a form. You can still register children by hand. For a short break there is still "Pause registration".
- **People in charge in the confirmation email:** {leitung} now fills in by itself. The app takes the name of whoever has the role “Leitung” in the team of the event. With several people, all names are there.
- If the team changes, the emails on the website follow by themselves.
- **One insurance for all events:** Enter it once under “Settings”, “Insurance”. It then stands wherever an email uses {versicherung}.
- An event can still have its own text for each of these. What you already entered for an event stays and has priority. Empty the field to use the automatic value.
- **Email address per event:** Under “Settings → Title, date and place” you can enter an email address for the event. {leitung mail} puts it into the emails. Families do not get personal email addresses or phone numbers of the people in charge.
- Event templates can have an email address too. New events take it over.
- **Archive finished events:** under "Settings → Archive event" you archive an event once it is over. It then disappears from the app and from the website, and the data of the families is erased: names, contact details, answers and messages. Title, date, costs and the plan without names stay in the new archive. This cannot be undone.
- **Archived by itself:** every event has a date for this in its timeline, 90 days after the last day or as long as you keep families without consent. You can change or remove it. On that day the app archives the event by itself, unless a registration is not paid or a child still has pocket money.
- **Badges:** after archiving, the app remembers who was there, for the team and for children whose families agreed to being stored. You see it in the team, in registrations and with the family: bronze from 3 events, silver from 5, gold from 10, platinum from 20.
- Do you still need the list of participants, for example for subsidies? You can save it as a file before archiving.
- **Folders for each event:** under "Settings → Folders and photos" in an event you create its folder in Files with one click, for example `/Leiterrunde/Aktionen/2027/Zeltlager`. If the folder is already there, the app uses it. The overview of the event links to it.
- **Photos from parents:** in the same place you create a photo folder, for example `/Fotos/2027/Zeltlager`, and decide for each event whether parents can upload photos. They get a link and need no account. They only upload and do not see any photos, not even those of other families. The photos arrive in the subfolder "Von Eltern". In emails, {fotolink} stands for the link.
- **Photos for parents:** a second link shows parents only the photos your team puts into the subfolder "Für Eltern". Nothing gets there by itself. In emails, {fotogalerie} stands for this link. There are new example texts for both links.

### After the update

- For visibility, tags and switching off registration, the website needs version 3.13.0 of the plugin. It is best to update it first.
- If your confirmation email uses {leitung mail}, enter an email address for the event or in its template. Without one, families get the standard confirmation instead of your text.
- Existing events get a date for archiving too. For events that ended long ago it is one month after the update. Until then you can change or remove the date in each event under “Settings → Archive event”.
- Folders and photos are switched off at first. You switch them on in the settings of the app under "Folders and photos", where you also set the paths. The paths have to begin with a team folder.
- Archiving or deleting an event ends both links. The app never deletes folders and photos in Files. Please delete photos there that you no longer need.
- For both links on the family page, the website needs version 3.15.0 of the plugin.

## 0.0.34 – 2026-12-27

### New

- **Editor for registration fields:** You no longer have to write the fields of the registration form as JSON. Add, edit, move and remove them with a few clicks, and choose for each one what kind of answer it needs and whether it is required. You find the editor in the settings of an event under “Registration”, and also in templates, in shared field sets and in the administration settings.
- In an event you can add the fields of a shared field set with one click.
- A template now shows the fields it gets from its field set. You can change one of them just for this template.
- If you rename a field, the answers already given stay with it.

### Fixed

- **Only one membership per person:** When a member registers for several events, you now get only one request. Your decision counts for all registrations of this person. If the person is already verified, the app does not ask again. Until now the same member could be in the list several times, mainly when the family does not have its data stored permanently.
- Two entries count as the same person if name and birthdate match, and also the email address of the family or the member number in the same association. If only name and birthdate match, you still decide. "Memberships" then shows a note, and once both are verified, they become one entry.

### After the update

- Memberships and requests that exist more than once are merged automatically during the update. If somebody who is already verified still has a registration waiting, it is confirmed shortly afterwards. If you confirm an event by hand, that stays with you.

## 0.0.32 – 2026-12-26

### New

- **Day plan:** Every event now has a “Day plan” tab. Plan each day with times, a place, notes and who is responsible, for example activities, meals, kitchen duty or the night watch. A group like “Tent 3” can be responsible, or people from the team. You can add an entry for several days at once.
- Everyone who may see events sees the day plan. Everyone who may edit events can change it. It does not appear on the website.
- If you move the whole event, the day plan moves with it.
- **A normal day in templates:** In a template you can enter what is the same every day, such as waking up and the meals with kitchen duty. New events from this template get it in their day plan. Single days can still be changed, or an entry on all days where it is the same. For events you already have, use “Fill in the normal day”.
- **Duties that move on:** Under “Assign duties” you choose the day leaders. Each of them has kitchen duty the next day, then cleaning duty, then the kiosk if it is switched on. The day plan shows who has which duty.

### Changed

- **Kiosk only on the days of the event:** Purchases now count for a day of the event. You can choose another one of these days, and the kiosk clearly shows when it is not today. Pocket money can still be paid in and out at any time.

## 0.0.30 – 2026-12-25

### New

- **Members first:** The registrations of an event now show verified members at the top, then members you have not verified yet, then everyone else. Within each group, whoever registered first comes first. A label next to the name shows who is a member.
- **Pre-sale only for verified members:** If you confirm anyone else during the pre-sale, the app warns you and asks first. “Confirm all” leaves out everyone without a verified membership. Children with an exception count like members.
- **Reject a registration:** You can now reject a registration that is not confirmed yet or is on the waiting list, member or not. The family gets its own email about it.
- **Reason for rejecting and cancelling:** When you reject a registration or a membership, or cancel a registration, you can give a reason. The family reads it in the email. If you reject a membership, the family now always gets an email while its registration is still open.
- **Change the member number:** Leiterrunde admins can correct a wrong member number, under “Memberships” and in the menu of the registration.

### Changed

- You can now also verify or reject a membership right in the menu of the registration.

### Fixed

- Importing the member list can no longer stop with “Internal error” after the list has already been saved. In that case, memberships whose number was no longer on the list did not end either.
- Error messages when changing a registration are now translated.

### After the update

- For the reason to appear in the emails, the website needs the plugin “Leiterrunde Anmeldung” 3.12.0 or later.

## 0.0.29 – 2026-12-25

### New

- **Merge a misspelled child:** If a child is stored twice in the same family because its name was misspelled, you can now merge the two. Choose “Merge with another child” in the child's menu, or simply correct the name. All registrations stay with their status, payment and pocket money. If there are two for the same event, they are marked, and you cancel the one you don't need.

### Changed

- **Details only for the team:** Everyone with the permission sees who is registered. Contact details, birthdates, answers, payments and messages are now only visible to the team of that event, and only the team can change its registrations. For this, the person in the team must be linked to a Nextcloud account under “People”. Leiterrunde admins still see everything. You can give this to other roles with the new permission “See all data of registrations without being in the team”.
- **Families only for admins:** Only Leiterrunde admins still see the “Families” area, and only they can register children by hand. You can open it for other roles again with “Read families” under “Roles & permissions”.
- **Places at a glance:** The bar under “Registrations” now also shows registrations that are not confirmed yet, hatched and with their number. If there are more than places, a line marks the last place.
- **Confirming when full:** If you confirm a single registration although all places are taken, the app asks first.

### Fixed

- If you cancel an unpaid registration in the list, its open amount now disappears from Finances. If you reactivate it, the amount comes back. Paid registrations and earlier cancellations stay as they are.

### After the update

- Add everyone who takes part under “Team” on each event. Otherwise only admins see contact details, answers and payments there.
- Check under “People” that everyone in the team is linked to their Nextcloud account. They also need the permission to see registrations. Board and treasurer already have it, and you can give it to leaders under “Roles & permissions”.

## 0.0.28 – 2026-12-25

### New

- **Register children by hand:** The team can register children directly in Nextcloud, for example from paper forms. Search for a known family or add a new one. For the family to get emails about it, this needs the WordPress plugin 3.11.0.
- **Protecting family data:** If one account opens unusually many different families in a short time, it is slowed down and finally locked until you unlock it in the settings. Registrations on the website are never affected. You can change the limits or turn this off.
- **Kiosk with pocket money:** Pay in pocket money and let children shop at the till on a laptop, with pictures of the products. A daily limit applies to everyone, and you can change it for single children and days. The till shows in grey what a child can no longer afford.
- **Selling without internet:** If the connection drops, keep selling. The till sends the sales as soon as it is back online. Use only one laptop while offline, keep the page open and don't log out of Nextcloud before everything is sent.
- **Correcting mistakes:** Every kiosk booking can be undone and stays visible in the history.
- **Messages to families:** Write to all families of an event or only to some. A packing list, for example, can also go to families who register later.
- **Email templates:** Save texts with placeholders for name, event and price, and use them again.
- **Your own registration confirmation:** Set your own text for each event. This needs the WordPress plugin 3.11.0.
- **Bank account per event:** Choose which account families pay into. This needs the Finances app 0.0.11.
- **Receipts:** Upload and check receipts on the event page.

### Changed

- **Clearer event page:** Fewer tabs, a list of what needs to be done and all settings in one place.
- **Sibling price:** It now also applies when a brother or sister is registered later.
- **One confirmation per family:** Siblings confirmed by the team get one email together.
- **Known families:** Registrations of families you already know are checked more reliably.
- **Email address of a family:** A registration no longer changes the stored address. The team changes it under "Families".

### Fixed

- Installing the app on a completely new Nextcloud 29, 30, 31 or 32 works now. Until now it stopped with an error. Existing installations were not affected.

### After the update

- Members of the board, treasurers and administrators can use the kiosk. Give others the right under "Roles & permissions".
- Open and save each published event once, so that the website gets the new details.
- Links for merging families from emails sent before the update no longer work. If a family has such a link, merge the two entries by hand under "Families".
