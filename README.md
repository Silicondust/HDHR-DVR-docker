# HDHR-DVR-docker
Docker Wrapper for SiliconDust's HDHomeRun DVR Record Engine with UI for DVR Management

Image: `ghcr.io/silicondust/hdhrdvr-docker` (amd64, arm64 and arm/v7)

Documentation: the [wiki](https://github.com/Silicondust/HDHR-DVR-docker/wiki)

The container runs SiliconDust's HDHomeRun DVR record engine, and the **DVR Manager** - a web UI for the engine's settings, your recordings, the account's recording rules, what's coming up, your tuners, and diagnostics when something isn't right.

The image doesn't contain the record engine. It downloads SiliconDust's latest engine each time the container starts - you need internet for the DVR anyway.

## Requirements
- **Host networking.** The HDHomeRun system needs everything on the same network to find tuners (using UDP broadcast), and to be found by the player apps and other record engines - so the container must be connected to the host network (`--network host`).
- **Two folders** on the host: one for the recordings (`/dvrrec`), and one for the container's data (`/dvrdata` - the engine, its config and the UI settings; keep it between updates).

## Quick start
```
docker run -d --name dvr \
  --restart=unless-stopped \
  --network host \
  -e DVRUI_PORT=18080 \
  -e PUID=1000 \
  -e PGID=1000 \
  -e DVRUI_TZ=Europe/Lisbon \
  -v /path/to/hdhomerun/data:/dvrdata \
  -v /path/to/hdhomerun/recordings:/dvrrec \
  ghcr.io/silicondust/hdhrdvr-docker
```
Or with Docker Compose:
```
services:
  dvr:
    image: ghcr.io/silicondust/hdhrdvr-docker
    container_name: dvr
    restart: unless-stopped
    network_mode: host
    environment:
      - DVRUI_PORT=18080
      - PUID=1000
      - PGID=1000
      - DVRUI_TZ=Europe/Lisbon
    volumes:
      - /path/to/hdhomerun/data:/dvrdata
      - /path/to/hdhomerun/recordings:/dvrrec
```

| Variable | |
| -------- | -- |
| DVRUI_PORT | The port of the DVR Manager (default 80) |
| PUID / PGID | Run the record engine and the UI as this user and group (default: the engine runs as root). Set both - PGID defaults to PUID if it's left out. `PUID=0` runs everything as root: only for rootless Podman/Docker, where root in the container is your own user |
| DVRUI_TZ | The timezone the UI shows times in (default UTC) |
| DVRUI_ENABLE | `full` (default), `minimal` (Dashboard, Diagnostics and Settings) or `none` (just the record engine) |

Then open the DVR Manager at `http://<host>:<DVRUI_PORT>`. The Dashboard shows the record engine and the tuners it found.

On a NAS, follow the [Synology](https://github.com/Silicondust/HDHR-DVR-docker/wiki/Updating-from-the-Synology-SPK-to-Container) or [QNAP](https://github.com/Silicondust/HDHR-DVR-docker/wiki/Updating-from-the-QNAP-QPKG-to-Container) guide.

### Rootless Podman or Docker
A rootless container is started by an ordinary user, not root. Root inside the container is then that user on the host, not the host's root. So set `PUID=0` and `PGID=0`: the record engine and the UI run as root inside the container, which means as you on the host, and the recordings and data are owned by you.
```
podman run -d --name dvr \
  --network host \
  -e DVRUI_PORT=18080 \
  -e PUID=0 \
  -e PGID=0 \
  -e DVRUI_TZ=Europe/Lisbon \
  -v /path/to/hdhomerun/data:/dvrdata \
  -v /path/to/hdhomerun/recordings:/dvrrec \
  ghcr.io/silicondust/hdhrdvr-docker
```
The container log says whether it's rootless. Use `PUID=0` only in a rootless container: in an ordinary (rootful) container, root inside it is root on the host, and the log warns about it.

With Podman, another way is `--userns=keep-id --user 0:0` with `PUID`/`PGID` set to your own IDs (`id -u`, `id -g`). Your user is then the container's `dvr` user, so the engine and the UI run as you without running as root even inside the container.

### Without host networking: IPv6
Where host networking isn't available (e.g. Docker Desktop, or a bridge network with `-p`), the container can't find tuners by broadcast. The UI then relies on SiliconDust's cloud discovery, which lists the devices registered from your network's public address. On a network with IPv6, the tuners and record engines can be registered under its IPv6 address only - and then only the IPv6 cloud discovery lists them, which the container can only reach if its network has IPv6. Docker's default bridge network doesn't, so the UI finds no tuners, and the discovery log says `Cloud discovery (IPv6) failed`. Create a network with IPv6 and use it:
```
docker network create --ipv6 dvr6
docker run -d --name dvr --network dvr6 -p 18080:18080 -e DVRUI_PORT=18080 ...
```
With Docker Compose, add `enable_ipv6: true` to a network in `networks:` and put the service on it. A bridge network is fine for trying out the UI, but use host networking for recording: the player apps and other record engines can't reach a record engine inside one.

## Updating
Pull the new image and recreate the container with the same volumes and options. Restarting the container also updates the record engine, or use the engine update on the Dashboard. See [Updating](https://github.com/Silicondust/HDHR-DVR-docker/wiki/Updating).

**Moving from Docker Hub:** the image is now released as `ghcr.io/silicondust/hdhrdvr-docker`. `demonrik/hdhrdvr-docker` on Docker Hub is still updated for a while - to move, only the image name changes. See [Moving from Docker Hub](https://github.com/Silicondust/HDHR-DVR-docker/wiki/Updating#moving-from-docker-hub).

**Test builds:** to try the next release before it's out, use `ghcr.io/silicondust/hdhrdvr-docker:test`. It's rebuilt as changes are made, so it can have bugs. Its release notes list the changes since the last release. Once the release is out, `test` is the same image as `latest` until the next test build. Test builds are only on ghcr.io.

## Documentation
- [Installing](https://github.com/Silicondust/HDHR-DVR-docker/wiki/Installing) - more examples, and first steps
- [Configuration](https://github.com/Silicondust/HDHR-DVR-docker/wiki/Configuration) - environment variables, volumes, users and ports
- [Using the DVR Manager](https://github.com/Silicondust/HDHR-DVR-docker/wiki/Using-the-DVR-Manager) and its [Settings](https://github.com/Silicondust/HDHR-DVR-docker/wiki/Settings)
- [Device Discovery](https://github.com/Silicondust/HDHR-DVR-docker/wiki/Device-Discovery)
- [Troubleshooting](https://github.com/Silicondust/HDHR-DVR-docker/wiki/Troubleshooting)

## Source and License
The source is at https://github.com/Silicondust/HDHR-DVR-docker - originally written by Rik Dunphy, and now maintained by SiliconDust.
Report issues and send pull requests there.

Released under the MIT License - see [LICENSE](LICENSE).
