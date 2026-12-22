# PanelAlpha for Keel

Sell WordPress hosting on a [PanelAlpha](https://www.panelalpha.com) panel from
[Keel](https://keellayer.com). A Keel port of PanelAlpha's own WHMCS module
([panelalpha/panelalpha-for-whmcs](https://github.com/panelalpha/panelalpha-for-whmcs),
release 1.7.1), under the same Apache 2.0 licence.

**Status: tested against a PanelAlpha Multi Server panel:** connection test, plan
list, create, number of sites, suspend, unsuspend, change of plan, sign-in link,
usage and terminate.

`extensions/panelalpha` is a provisioning module. For each service it creates
a PanelAlpha service on the plan the product names, owned by a PanelAlpha user
for the customer, and suspends, unsuspends, deletes and re-plans it. Customers
sign in to PanelAlpha with Keel's control panel button.

## Requirements

- Keel 1.7.3 or later.
- A PanelAlpha panel and an admin API token for it.

## Install

1. Copy `extensions/panelalpha` into Keel's `extensions/` folder.
2. In PanelAlpha, open **Configuration, Admins** and use **Enable API Token**
   on the admin account Keel should act as. Copy the token.
3. On **Infrastructure, Servers and connections**, add a server with the module
   **PanelAlpha**: the panel's host name, the port of its admin API (8443 when
   left empty), the API token in the token field, and **Secure** on. Optionally
   enter the address your customers sign in on, which then goes in the welcome
   email. Press **Test**: it reads the panel's list of WordPress instances and
   changes nothing.
4. On the product, choose the module **PanelAlpha** and pick the plan from the
   panel's list.

Keel loads an extension folder only when it carries Keel's signature, or on an
installation with a developer licence.

Keel checks the panel's certificate against its host name. A panel with a
self-signed certificate needs a trusted one first.

## What it does

- **Create.** Finds the PanelAlpha user for the customer, or makes one, then
  creates a service on the product's plan. A new user is given the service
  password Keel generated. Keel records the PanelAlpha user and service on the
  service, with the user's email as its username, which the welcome email
  shows. Keel never emails a password, so customers sign in with Keel's control
  panel button. Creating a service that already has one changes nothing.
- **Which user.** The user the customer's other PanelAlpha services on the same
  server already use. Otherwise a new user, unless PanelAlpha already has a
  user with the customer's email: that user is used only when the customer's
  email address is verified in Keel and the user has no services yet, and the
  order is refused otherwise. Nobody can order with someone else's email and
  sign in as them. When the service cannot be created, a user made for it is
  removed again.
- **Number of sites.** Sell it as a configurable option with the provisioning
  key `websites`. The value is sent as the service's limit of sites on create
  and on every change of plan. With no option the plan's own limit applies.
  PanelAlpha takes a number of 1 or more, and any other value is refused.
- **Suspend, unsuspend.** A service already in that state counts as done.
- **Terminate.** Deletes the service and its sites. The PanelAlpha user is
  deleted too when it has no services left. A service already gone counts as
  done.
- **Change of plan.** Moves the service to the plan of the new product.
- **Sign-in.** The control panel button asks PanelAlpha for a one-time sign-in
  link for the service's user.
- **Usage.** Keel's usage readings take the service's disk use and the month's
  bandwidth from PanelAlpha, for allowance warnings and overage billing.
- **Passwords.** The password Keel generates for a new user uses only the
  symbols PanelAlpha's own module uses. Keel's change of password is not
  offered; users change their password in PanelAlpha.

## Changes from the WHMCS module

Added:

- An existing PanelAlpha user with the customer's email is linked when the
  customer has verified that email in Keel and the user has no services. The
  WHMCS module refuses and leaves staff to fill in the user by hand.
- A user created for a service PanelAlpha then refuses is removed again.

Changed:

- The plan is chosen on the product from the panel's list, not from the WHMCS
  product settings screen.
- The number of sites comes from Keel's `websites` option.
- The welcome email is Keel's own. It gives the user's email and the sign-in
  address set on the server, and no password; the WHMCS module emailed a new
  user their password.
- Customers and staff sign in with Keel's control panel button, which uses
  PanelAlpha's user sign-in link.
- Disk use and bandwidth go to Keel's usage readings.

Left out, because Keel has no place for them in a provisioning module:

- Upgrading a PanelAlpha trial to a paid service.
- Selling PanelAlpha plugin and theme packages as product add-ons.
- Creating a WordPress site with a default theme and name when the service is
  created.
- Manual termination, which held a termination until staff confirmed it.
- Choosing the hosting server or location, and the plan's other hosting
  account settings: the panel's own plan rule places the service and sets them.
- Billing for active WordPress sites, remote backup size and visitors.
- Signing staff in to the cPanel, DirectAdmin or Plesk account underneath a
  service.
- Importing services that already exist in PanelAlpha.
- The add-on that lets PanelAlpha show Keel invoices in its own client area
  (Direct Billing), and its DNS manager bridge.

## Tests

The tests run inside a Keel source tree with its Composer packages installed,
against faked PanelAlpha answers in the shapes a Multi Server panel sends:

```sh
sh tests/run-in-keel.sh /path/to/keel
```

## Licence

Apache 2.0. See [LICENSE](LICENSE) and [NOTICE](NOTICE).
