# 00: Original Requirements

This is the original application definition written by the project owner. It was the
top-level `README.md` until planning finished, and it is kept here unchanged as the source
requirements for this plan. Where the plan differs from it, the plan and the decision log in
[09-open-questions.md](09-open-questions.md) take precedence.

---

# Kneppetelt
Simple public file sharing system for small business
--

More to come

# Initial Application definition for Claude Code
A modular web based linux server hosted file sharing and receiving system for small business, modularity comes down to features being able to turn on/off in back end confiog, application simple enough it can be deployed with a git clone, and just add that directory to an apache httpd web server, and set up configuration - so the root of this file systrem will be web root, index for front end must come from here.  Please do normal git things for me, create feature branches and commit and push changes, but PR's do not get created without me requesting. Please create and maintain CLAUDE.md and create CHANGELOG, gitignore and htaccess files and other things that make sense for the project. Copyright will be J.T. Stokkeland and include a link to the git repo, but please block access to most non-web files with htaccess, so that README for instance should not be loaable on web server.

- Language used could be anything readily available from Ubuntu repo's, like PHP or Python or other things. For front end utilize jquery and other common available things, whatever makes sense here as long as we can make upgrades as simple as "git clone, then run a upgrade migrate action".
- Back end database - I already have MariaDB installed - but open to use something else if it makes a difference - even sqlite files
- back end configuration in a default settings file, with local overrides for things needed configured, like paths and databases and options.
- options to turn a feature or module on off can be in the back end database.
- the layout should be a bit theme'able - perhaps with a custom css file, we should include a modern simple dark and light theme the user can select from, which themes available to select from  should be configurable in back end.
- API's are not for public use or integration now, that may come in future, only used by the front end and the direct download links perhaps, whatever makes sense.
- we will host this on Ubuntu 26 or newer, lets try make sure we are "post quantum" ready with any encryption and hashing done, as lomg as stuff we integhrate to supports it.
- things like authentication should be modular, initially we will have a local-user database, as well as an integration with EntraID (oAuth?).
- Email integration must be possible with Resend as well as Sendgrid, configuration to choose which one.
- Types of users
  - Business/Owner Admins (corp auth) - can manage groups/users etc)
  - Business/Owner Users (corp auth)
  - Guest Authentication User (e.g. client/customer - must log in to the system in some fashion, not corp-auth)
  - Guest Token Uer (like one-time or limited time user) - such as "have the link and it works")
  - Public (read only) access - have the link and you can download - link may be for many/multiple
- File Systems - back end
  - A file system should be modular - for now we need these two:
    - Local file system path
    - Azure Blob storage option (but http front end channeled through this application so the back end is hidden)
- File Sharing and Receiving
  - these would use the file systems (repos) - Sharing is one module, receiving (uploads by non-corp) be another
  - two file shares may be on the same file system but never share folders, no overlaps - so a new file share should be a new folder in  file system
- front end access to files
  - guest/public access must never have the filename or path in the url, it should just be a unique unpredictable link
  - only file browsing, access for corp users only - can have predictable easy url's
- Authentication
  - Built in local user database
    - could be used for all of it, but needs the ability to enforce that corp users must use a certain type, e.g EntraID/SSO or other auth methods added in future) 
    - Always used for guest users
  - Exactly how to do token and public access "have url only" would probably just be by database entries?
  - EntraID - like oAuth perhaps - please include markdown files about how to configure this in Entra.
  - possible to add other ways in future - likely a bit flexible on how to tie together users? User Object must always be in the database for this applicatiom, it will require email address for everyone, and a name for all corp users, so perhaps a way to tie email as main usermame to a UPN with entra, but optional other properties, like the separate email property. 
  - backend configuration shoudl allow enforcing that all corp users must use as certain method, like EntraID/SSO, switch to that after initial setup has everyone on it.
- MFA
  - EntraID will take care of it on that side
  - For Local database use, as well as Authenticated guest users, 2FA should be default on and mandatory, configurable
  - 2FA can be via Email or (and) Authenticator app, with qr code if possible?
- Authorization
  - looking for recommendations how to tie users and things together here - some hints but not sure how to tie it
  - All authorizations are done by settings in the application
  - shares and receivable are handled separately
  - Corp groups - directly tied to shares perhaps?
    - Access for Business/Owner users will be managed by groups configured within this systems
    - Admins can manage these groups, and give other users access to groups as one of these:
      - group-manager : can add/remove users from group and manage their access
      - contributor : can list items in assigned shares, add/delete/download
      - view-only : can list items in assigned shares 
      - owned-only : can not list items other than what user has added themselves, can add/remove those - meaning they can share and manage their own files for external       
    - a user can belong to multiple groups/shares
  - only group-managers and admins can manage guest users 
  - public users are probably more adhoc/time limited stuff?
  - guests/public can never have browsing, only direct links to retrieve (or upload).
  - there may be cases of putting multiple guests in a group, such as all users of a client company to receive a new version of something. I think we should have two types of multi-sharing; 
    - for authenticated users - example uses be for confidential and sensitive info to be shared to trusted users.
    - for mass-distribution - this may a list thing?  not sure here, looking for suggestions.

- all operations done in the web UI by admins/staff should also be possiblke to do on CLI, probably API calls so that authentication can bew included
- system maintenance, like log and session purging etc - ready to be ran by a cron job

- create comprehensive docs in markdown format, include diagrams etc where needed

- Feature descriptions - objectives of what we can do
  - Staff to share any type of files with other staff
  - Staff to share sensitive files with authenticated outsiders
  - staff to share non sensitive files with individuals
  - staff to mass-share non-sensitive files 
  - staff to give guests or staff ability to upload/send files
  - all sharing/requests to be sent by email from the system with the specific links
  - audit log all operations
  - all share or upload allowance need to have a time limit, default is 30 days, configurable.  for public/guest ones there should be options to limit download counts total and per time period as well.
  - things that makle sense to be configurable should be configurable either as defaults in back end or things that are user/guest/staff related in the admin



 


