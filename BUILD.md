# Build GUI Plus from source

You’ll need Bash, Go 1.25.4, tar with xz support and either md5sum or the macOS md5 command. Run this from the repository root on Linux or macOS. Choose a new output directory outside the repository.

```bash
./build.sh /tmp/gui-plus-build
```

The script builds the three static Linux x86-64 workers, copies the web interface and event handlers, then creates the Unraid package. It uses the version in the plugin manifest. The output directory contains the unpacked files under `usr`, a `.txz` package and a matching offline installer named `gui.plus.plg`.

Use the installer and package from the same build. Archive timestamps can change the checksum even when the contents match. The local installer uses the checksum of your own package.

For a clean install, copy both files to `/boot/gui.plus-install/` on your test server. Follow the [offline installation instructions](README.md#updates-offline-installation-and-removal). Unraid may skip installation if the same version is already installed. Never uninstall a working copy just to change the installer filename.

The package includes the banner catalogue but no community artwork. You don’t need the `banners` folder to build it.
