/**
 * Facebook leads -> Waiting list sync (Kirkcaldy Dental, 12 Nov 2026)
 *
 * Meta's own Google Sheets connection writes every Facebook/Instagram form sign-up into the
 * separate sheet "Kirkcaldy Dental - Facebook leads". This copies each new one into the
 * Waiting list tab (Source = facebook / instagram) every 5 minutes, so the Dashboard,
 * KPIs, Weekly tab and call tracking count them. It never deletes or edits the Facebook sheet.
 *
 * INSTALL (once): paste this file into the Waiting List sheet's Apps Script project as a new file
 * (Extensions > Apps Script > + > Script > name it fb-sheet-sync), Save, then run fbsInstall once
 * and click Allow. That's it.
 *
 * Self-contained: every name starts with "fbs" so it can't clash with the other script files.
 *
 * WELCOME EMAIL (added 12 Nov, owner's request): each NEW Facebook/Instagram lead (not duplicates) gets one
 * automatic email from the Waiting List account asking them to reply with their date of birth and the first line
 * of their address (the Facebook form doesn't ask for these). The result goes in the "Email status" column.
 * Replies land in the info@ inbox. Website sign-ups already get their own confirmation email, so they are not sent this.
 */
var FBS_SOURCE_ID = "1AIx9OgZskVsrTcmH91_UPyzjXijUOE4gkosfM15Hf2k";   // "Kirkcaldy Dental - Facebook leads"
var FBS_TAB = "Waiting list";

function fbsInstall() {
  ScriptApp.getProjectTriggers().forEach(function (t) { if (t.getHandlerFunction() === "fbsSync") ScriptApp.deleteTrigger(t); });
  ScriptApp.newTrigger("fbsSync").timeBased().everyMinutes(5).create();
  fbsSync();
}

function fbsSync() {
  var lock = LockService.getScriptLock();
  if (!lock.tryLock(20000)) return;
  try {
    var src = SpreadsheetApp.openById(FBS_SOURCE_ID).getSheets()[0].getDataRange().getValues();
    if (src.length < 2) return;
    var sh = SpreadsheetApp.getActive().getSheetByName(FBS_TAB);
    var data = sh.getDataRange().getValues(), head = data[0];
    var col = function (name) { return head.indexOf(name); };
    var cId = col("Lead ID"), cPhone = col("Phone"), cEmail = col("Email");
    var seenId = {}, seenPhone = {}, seenEmail = {};
    for (var r = 1; r < data.length; r++) {
      var id = String(data[r][cId] || "").replace(/^l:/, "");
      if (id) seenId[id] = true;
      var pk = String(data[r][cPhone] || "").replace(/\D/g, "").slice(-10);
      if (pk.length === 10) seenPhone[pk] = String(data[r][cId] || "");
      var ek = String(data[r][cEmail] || "").trim().toLowerCase();
      if (ek) seenEmail[ek] = String(data[r][cId] || "");
    }
    var sh0 = src[0].map(function (h) { return String(h).trim(); });
    var s = function (row, name) { var i = sh0.indexOf(name); return i < 0 ? "" : row[i]; };
    var famIdx = sh0.findIndex(function (h) { return /family/i.test(h); });
    var out = [];
    for (var i = 1; i < src.length; i++) {
      var row = src[i];
      var lid = String(s(row, "id") || "").replace(/^l:/, "");
      if (!lid || seenId[lid]) continue;
      var phone = String(s(row, "phone_number") || "").replace(/^p:/, "").replace(/\s/g, "");
      if (/^\+44/.test(phone)) phone = "0" + phone.slice(3);
      var email = String(s(row, "email_address") || "").trim();
      var pk2 = phone.replace(/\D/g, "").slice(-10), ek2 = email.toLowerCase();
      var dupOf = (pk2.length === 10 && seenPhone[pk2]) || (ek2 && seenEmail[ek2]) || "";
      var fam = famIdx < 0 ? "" : String(row[famIdx] || "");
      fam = /^yes/i.test(fam) ? "Family" : /^no/i.test(fam) ? "Just me" : "";
      var created = new Date(String(s(row, "created_time")));
      var platform = String(s(row, "platform") || "").toLowerCase() === "ig" ? "instagram" : "facebook";
      var rec = {
        "Signup Time": isNaN(created) ? new Date() : created,
        "Name": String(s(row, "full_name") || ""),
        "Phone": "'" + phone,
        "Email": email,
        "Postcode": String(s(row, "postcode") || "").replace(/^z:/, ""),
        "Adult/Child/Family": fam,
        "Source": platform,
        "Status": dupOf ? "Duplicate" : "",
        "Notes": "Copied automatically from the Facebook leads sheet" + (dupOf ? " – same phone or email as an earlier sign-up" : ""),
        "Lead ID": lid,
        "Logged at": new Date(),
        "Ad name": String(s(row, "ad_name") || ""),
        "Ad ID": "'" + String(s(row, "ad_id") || "").replace(/^ag:/, ""),
        "Form ID": "'" + String(s(row, "form_id") || "").replace(/^f:/, ""),
        "Organic?": String(s(row, "is_organic")).toLowerCase() === "true" ? "Yes" : "No",
        "Duplicate of": dupOf,
        "Email status": (!dupOf && email) ? fbsWelcomeEmail(email, String(s(row, "full_name") || "")) : ""
      };
      out.push(head.map(function (h) { return rec.hasOwnProperty(h) ? rec[h] : ""; }));
      seenId[lid] = true;
      if (pk2.length === 10 && !seenPhone[pk2]) seenPhone[pk2] = lid;
      if (ek2 && !seenEmail[ek2]) seenEmail[ek2] = lid;
    }
    if (out.length) sh.getRange(sh.getLastRow() + 1, 1, out.length, head.length).setValues(out);
    if (typeof healthMark === "function") healthMark("fbsSync", true, 0, out.length + " copied");
  } finally { lock.releaseLock(); }
}

// Welcome email for Facebook/Instagram leads. Wording rules: "waiting list" only, no promises, no offers.
function fbsWelcomeEmail(to, fullName) {
  var first = String(fullName || "").trim().split(/\s+/)[0] || "there";
  if (first === first.toLowerCase() || first === first.toUpperCase())
    first = first.charAt(0).toUpperCase() + first.slice(1).toLowerCase();
  if (MailApp.getRemainingDailyQuota() < 25) return "Not sent: daily limit";
  try {
    MailApp.sendEmail({
      to: to, name: "Kirkcaldy Dental & Implant Clinic", replyTo: "info@kirkcaldydental.co.uk",
      subject: "You're on our waiting list – Kirkcaldy Dental & Implant Clinic",
      body: "Hi " + first + ",\n\n" +
        "Thank you for joining the waiting list for Kirkcaldy Dental & Implant Clinic, a new NHS dental practice " +
        "opening soon at 23–25 Tolbooth Street, Kirkcaldy KY1 1RW.\n\n" +
        "A member of our team will give you a call to take a few details.\n\n" +
        "If it's easier, you can simply reply to this email with:\n" +
        "  • your date of birth\n" +
        "  • the first line of your address\n" +
        "  • the name and date of birth of anyone in your family you'd like to add\n\n" +
        "and we'll add them to your waiting-list details.\n\n" +
        "Joining the waiting list doesn't register you with the practice yet – we'll be in touch before we open.\n\n" +
        "Kind regards,\nKirkcaldy Dental & Implant Clinic\n23–25 Tolbooth Street, Kirkcaldy KY1 1RW\nkirkcaldydental.co.uk"
    });
    return "Sent (welcome email)";
  } catch (err) { return "Failed: " + String(err).slice(0, 80); }
}
