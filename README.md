# GUI Plus for Unraid

GUI Plus adds search, filters and shortcuts to the Unraid web interface. Open a share in **Explore** to see which containers and VMs use it, then follow the links to their folders, networks and storage.

I wanted to be able to click a network name on the Docker page and see which containers were using it. And if it’s a VPN, check which public IP they’re getting without opening a console.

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

## Find things on your server

Open **Settings → GUI Plus → Explore** and click **Open Explore**. If you haven’t already got an Explore tab, click **Add to menu bar**. You can search for a setting by name or pick an item and see what’s connected to it.

- On **Docker**, search by name or LAN port. With **Make Docker details clickable** enabled, click a network name to open it in Explore or hover over a path to see where it takes you.
- Give related items a tag, then choose **Quick filters** to put your favourite tags above the list. Docker, VMs, shares and plugins each have their own tags.
- On **VMs**, check which machines have a graphics card assigned, even when they’re stopped. Add the ones you use most to **Favourites** for quick access to their consoles.
- On **Shares**, filter by storage location or see which shares you’ve exported over SMB or NFS. On **Plugins**, filter by author or see which plugins had updates available when Unraid last checked.

![Docker page with tags and quick filters above the container list](assets/screenshots/docker.png)

Filtering only changes what you see. **Start All** and **Stop All** still affect every container.

If you connect to Unraid through Tailscale, try **Use Tailscale for Docker WebUI links** under **Docker → General** in GUI Plus. Supported links then use your server’s Tailscale address. Containers with their own LAN address keep it.

### Compare paths and application relationships

Say you’ve mapped the same folder to `/media` in Jellyfin and `/input` in HandBrake. **Compare mappings** shows the path on your server alongside the name each container uses.

![Container paths compared with the folders on the server](assets/screenshots/mappings.png)

If an application needs a separate database, open **Application relationships** in Explore. Review the suggestions from your saved templates or add the connection yourself. Click the chain beside the application on the Docker page to find the related containers.

![Application relationships showing which containers depend on each other](assets/screenshots/relationships.png)

These links tell you how things are set up. A mapped folder doesn’t tell you whether an application’s writing to it right now.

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

## Personalise the menu and header

Use **Menu bar** to move tabs, add dividers or combine Settings and Tools under **Management**. Under **Custom tabs** you can add an Unraid page, a website or a shortcut to another server. With Wake-on-LAN set up, you can wake a sleeping server from its shortcut.

Command tabs run as root on your server. Check the full command before enabling one. With no countdown, clicking the tab runs it straight away.

Banners are optional. Under **Banners** you can upload your own image or choose to preview and download artwork from the [banner collection](banners/README.md). The collection uses GitHub. Only use images from sources you trust. Star two or more local banners to rotate them. Switching banners off brings back your original Unraid header.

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
