# GUI Plus for Unraid

GUI Plus adds search, filters and shortcuts to the Unraid web interface. You can see which containers use a share, compare their path mappings and check which public IP address they’re using.

I’ve got quite a few containers on my server. If I want to update Emby, I’d much rather type `emby` than scroll through the whole lot looking for it. And once I’ve found it, why not click the network name to see what else is connected to it?

That’s where **Explore** comes in.

![Explore showing storage by share and links between items on the server](assets/screenshots/explore.png)

## Install GUI Plus

You’ll need Unraid 7.4.0 or later. Go to **Plugins → Install Plugin**, paste in the address below and click **Install**.

```text
https://raw.githubusercontent.com/SpaceinvaderOne/unraid-gui-plus/main/unraid-plugin/gui.plus.plg
```

Open **Settings → GUI Plus**. I’d start with **Enable recommended settings** on **Overview**. If you’d rather choose which sections to enable, open **Review recommended settings** first. You can change individual options afterwards.

![GUI Plus Overview with recommended settings and guides for each section](assets/screenshots/overview.png)

The storage summary on **Main** counts the array and pools together. Unraid’s own indicator counts just the array. GUI Plus hides that indicator while the summary’s on, unless you choose to show both under **Settings → GUI Plus → Main**.

### Already using Custom Tab?

You can use the rest of GUI Plus with Custom Tab installed. To use **Custom tabs** in GUI Plus, open **Custom Tab** first and note the names, pages and addresses you want to keep.

Removing Custom Tab deletes its settings. When you’re ready, remove it yourself on the **Plugins** page. Refresh GUI Plus and recreate your tabs under **Custom tabs**.

## Find a container on the Docker page

Here I’ve got 63 containers. Typing `emby` narrows the list down to one. I can see it’s running, which network it’s on and that there’s an update available.

![Searching for Emby on the Docker page, with one result out of 63 containers](assets/screenshots/docker-search.png)

One thing to bear in mind. Filtering only changes what you see. **Start All** and **Stop All** still affect every container.

If you’re looking for the same group of containers quite often, give them a tag. Under **Quick filters**, choose which tags you want as buttons above the list. Here I’ve clicked **Services** to show just the three containers with that tag.

![The Services quick filter showing PostgreSQL, Redis and MariaDB](assets/screenshots/docker.png)

With **Make Docker details clickable** enabled, hover over a network name, an IP address or a path. Click the network to open it in Explore, the IP address to copy it or the folder on your server to browse it.

## Open container WebUIs over Tailscale

Have you ever connected to your Unraid server over Tailscale, clicked **WebUI** on a container and wondered why it won’t open? Have a look at the address in your browser. You might find it’s trying to connect to your server’s LAN address, just as it would if you were at home.

In **Settings → GUI Plus → Docker → General**, switch on **Use Tailscale for Docker WebUI links**.

Say you’ve got Jellyfin on port `8096`. Open Unraid using your server’s Tailscale IP or its full MagicDNS name. Now when you click **WebUI** for Jellyfin, GUI Plus uses your server’s Tailscale IP and keeps port `8096`. There’s no need to edit the container template or keep a separate bookmark for when you’re away.

Open Unraid using its LAN address and you’ll get your usual links. Containers with their own LAN IP or Tailscale address keep their own links too. Your Tailscale access rules still need to allow the connection to that port.

## Which path do I put in the application?

Say you’ve mapped `/mnt/user/Media` to `/media` in Jellyfin. When you add a library in Jellyfin, it’s `/media` you need to browse to.

In **Explore → Path mappings**, select the container. You can paste a full path into **Translate a path** to see what the same file would be called inside the container.

![Jellyfin sees the Films folder under /media rather than /mnt/user/Media](assets/screenshots/mappings.png)

### Compare containers

What happens when one application tells another where it’s put a file?

Click **Compare containers** and choose the applications you want to check. You can also open **Compare mappings** directly from the Docker page.

![Jellyfin, Emby, NZBGet, Another App One and Another App Two compared by server path](assets/screenshots/compare-containers.png)

Look at the first row. NZBGet saves a file as `/downloads/Example.mkv`. Another App Two can use that exact path. Another App One can see the same file, but it knows it as `/incoming/Example.mkv`. If you pass it the path NZBGet reported, it won’t find the file there.

Different paths aren’t necessarily a problem. Jellyfin calls the Films folder `/media/films` and Emby calls it `/movies`. Both can play the same films. The `RO` beside each path tells you that neither can write to that folder through that mapping.

## Give each server its own banner

If you’ve got more than one Unraid server open, it’s quite easy to end up looking at the wrong one. I like to give each server a different banner so I can tell at a glance which one I’m on.

Go to **Settings → GUI Plus → Banners**. You can upload and crop your own image or open **Browse collection** to choose from the [community banners](banners/README.md). There are animated ones as well. Loading previews contacts GitHub. Download the ones you want to keep and they’ll appear in **My banners**.

![My banners with local artwork, favourite stars and a Play preview button for animated banners](assets/screenshots/banners.png)

Star a couple of banners and open **Rotation**. I quite like **On click**. Click the banner at the top of the page and it changes to the next one. You can also have it change as you move between pages or set a timer.

### Adjust the fade on each side

Have you ever found a banner you really like, only to find you can hardly read the server name once you’ve applied it?

Open **Header layout**. Under **Banner fade**, choose **Left**, **Right** or **Both sides**. Each side has its own colour, strength and width. Turn up **Strength** to show less of the picture behind the text, then adjust **Width** to change how far the fade reaches towards the middle.

![Header layout showing the banner above separate controls for the left and right fades](assets/screenshots/header-layout.png)

Here I’ve got a light background behind the Unraid logo on the left and a dark one behind the server name on the right. If it’s only the server name that’s hard to read, I’d start with a narrow fade on that side and leave the rest of the picture alone.

You can swap the logo and server name around, change the text colour on either side and add a shadow. Watch the header as you move the sliders. When you’re happy with it, click **Apply**. Switching off GUI Plus banners brings back your original Unraid header.

## See how your applications are connected

Open **Settings → GUI Plus → Explore** and click **Open Explore**. If you haven’t already got an Explore tab, click **Add to menu bar**.

If you’re about to stop a database, which applications might that affect? Open **Application relationships** in Explore. Check the suggestions from your saved templates or add a connection yourself. The chain beside a container on the Docker page lets you find the related applications.

![Application relationships showing which containers depend on each other](assets/screenshots/relationships.png)

You can also open a share to see which containers and VMs have a path mapped to it. That tells you which applications have access, not whether they’re using it at the time.

### VMs, shares and plugins

- On **VMs**, find machines with a graphics card assigned, even when they’re stopped. Add the ones you use most to **Favourites** for quick access to their consoles.
- On **Shares**, filter by storage location or see which shares you’ve exported over SMB or NFS.
- On **Plugins**, filter by author or see which plugins had updates available when Unraid last checked.

### Tag several items at once

Say you want a `Media` tag on both your Films and TV shares. Go to **Settings → GUI Plus → Shares → Share tags**, select both shares and click **Add tags**. Type `Media` and press Enter. If the tag already exists, GUI Plus uses it. Otherwise it creates the tag and adds it to both shares.

You can do the same with containers, VMs and plugins. Each page has its own tags and quick filters.

If you’re already adding or editing a share in Unraid, you’ll find **Tags** just below **Comments**. On an existing share the tags save straight away. On a new one, GUI Plus waits until Unraid creates the share.

Click the Explore shortcut beside a share to open its details with **Shares** already selected. You can go straight to the next share without searching the whole server again.

## Check where your space has gone

In **Explore → Storage**, select **Shares** and click **Calculate share sizes**. A full calculation can spin up disks. If you’ve got millions of small files, the file count may keep climbing while the number of locations checked stays the same.

**File size** shows the combined size of the files. **Space used** shows how much room they take up on disk. With compression, that can be quite a bit less. **Refresh ZFS space only** updates space figures for eligible datasets without recalculating file sizes.

Automatic updates and scheduled calculations are optional. Open **Calculation settings** or use **Settings → Scheduler**. Leave **Allow scheduled calculations to spin up sleeping disks** unticked to keep the last figures for sleeping disks. Check **Calculation details** for the age of the results.

## Recover a missing Docker network

If you’ve recreated your Docker image and reinstalled your containers, you might find a container’s network is set to **none** even though its saved template still shows the right name.

Recovery recreates selected containers and leaves them stopped. Mapped storage and Docker volumes are kept. You’ll lose any changes you made inside the container’s writable layer, so back up anything you need before proceeding.

1. Under **Settings → GUI Plus → Docker**, enable **Detect and recover missing Docker networks**.
2. On the **Docker** page, click **Review networks**. Stop any affected containers you want to reconnect. This interrupts the applications, so save your work first.
3. Check the network and port mappings. The template gives you the network name, but it can’t tell you all the original settings. For WireGuard, start the tunnel in the recovery window if offered. Otherwise use **VPN Manager**.
4. For an ordinary Docker bridge with automatic addressing, select the missing network and the containers to restore. If you used a custom subnet, restricted port bindings or an isolated network, recreate it with those settings yourself first. For Compose, use your original project.
5. Select **Restore and reconnect**. If the network already exists, select the containers and click **Reconnect**.

If an old bridge still occupies the subnet after you’ve recreated your Docker image, restarting Unraid can clear it. Check the network again before reconnecting.

### WireGuard and public IP checks

Before starting a container that needs the VPN, open the network in **Explore → Networks** and click **Check public IP**. You can also check a running container from **Explore → Docker**.

The check contacts IPinfo from your server and the selected network. If you choose to retry with ipify, that service also sees both public addresses. Your server handles DNS. A bridge test uses a temporary local container which GUI Plus removes afterwards. WireGuard checks use IPv4 only.

The result shows which public IP each connection used at the time. It won’t tell you whether traffic would stop if the VPN went down. An application with its own proxy settings may also use a different address. Select **Hide IP details** before sharing a screenshot.

## Customise the menu bar

Use **Menu bar** to move tabs, add dividers or combine Settings and Tools under **Management**. Under **Custom tabs** you can add an Unraid page, a website or a shortcut to another server. With Wake-on-LAN set up, you can wake a sleeping server from its shortcut.

Command tabs run as root on your server. Check the full command before enabling one. With no countdown, clicking the tab runs it straight away.

## Copy settings to another server

Use **Import, export & sync** to choose the tabs, server shortcuts and menu layout to copy. Check the file before sharing it. It can include commands and the connection details for servers referenced by your shortcuts.

I’d use **Merge** unless you want to remove tabs and servers on the destination that aren’t in your selection. Export the destination’s settings before using **Replace**. Direct sync needs a trusted SSH connection using a key for the root account. Otherwise use an export file.

Review imported commands under **Custom tabs** on the receiving server before showing them under **Menu bar**. Tags, banners and Docker and VM favourites stay on each server.

## Updates, offline installation and removal

For normal updates use **Plugins**. You don’t need to uninstall first.

For an offline installation, download the [portable installer](unraid-plugin/gui.plus-portable.plg) and the matching `.txz` from [packages/pluginmain](packages/pluginmain/). Put both in `/boot/gui.plus-install/` on your server. Keep the package name unchanged. For a new installation, save the installer as `gui.plus.plg` and run this in the Unraid terminal.

```bash
plugin install /boot/gui.plus-install/gui.plus.plg
```

If you’ve already installed GUI Plus offline under a different filename, keep that same `.plg` filename for the update and use it in the command above. Don’t uninstall just to change the filename.

To go back to Unraid’s usual interface without losing your settings, switch off GUI Plus in **Overview**. That affects everyone using this server.

Removing GUI Plus from **Plugins** deletes its settings, tags and local banner library. Export your tabs and server shortcuts first. Use **Download banner backup** under **My banners** for your artwork. The settings export isn’t a complete backup of the plugin.

## Help and source

Open **Settings → GUI Plus → About & help** or [report a problem](https://github.com/SpaceinvaderOne/unraid-gui-plus/issues). Include your Unraid and GUI Plus versions and the steps to reproduce it. Remove private addresses, keys and passwords from anything you share.

[Build from source](BUILD.md) · [GPL 3.0 licence](LICENSE) · [Third party notices](THIRD-PARTY-NOTICES) · [Banner credits](banners/CREDITS.md)

Banner artwork belongs to its respective rights holders. The software licence doesn’t cover the artwork.
