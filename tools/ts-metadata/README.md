# Recording metadata

Two scripts for the metadata the record engine keeps at the start of each recording, and what it needs to list a recording. They were written to find what a recording without guide data needs (DVR-29, record by channel and time).

- `tsmeta.php`: shows a recording's metadata, and the PIDs in it.
- `tsmake.php`: makes a test recording from a real one, with other metadata, or none.

They run with the container's PHP (`php85`), so nothing is installed on the host.

## The metadata

A recording is an MPEG transport stream (`.mpg`). The first 64 packets are on PID `0x1FFA`, and they hold JSON padded with `0xFF`:

- Each packet has a payload only (no adaptation field).
- The first packet has payload_unit_start set.
- That's 11,776 bytes for the JSON.

The JSON has the same fields as the episode's entry in the engine's `recorded_files.json`, without `Filename`, `PlayURL` and `CmdURL`. After it comes the ordinary stream: PAT, PMT, video and audio.

## What the engine needs (engine 20261204, December 2026)

The engine lists a recording only when its metadata has:

- `Title`
- `SeriesID`
- `ProgramID`, which can be any string, e.g. `manual-20251205-1600-5.1`

A file without one of these is logged as `Recorded: missing metadata <file>` and not listed, even with the channel and times. Other details:

- Only `.mpg` files count. A `.ts` file is ignored, with nothing in the log.
- When `Category` is missing, the engine adds `"Category": "series"` and rewrites the metadata in the file (logged as `metadata update`).
- Two files with the same `SeriesID` and `ProgramID` are both listed.
- **Without times:** a recording with only the three fields is listed, but has no `StartTime` to sort or date it by. Write the times and channel too:
  - `StartTime`, `EndTime`
  - `ChannelNumber`, `ChannelName`
  - `RecordStartTime`, `RecordEndTime`, `RecordSuccess`

The tests that showed this:

| Metadata in the file | Listed |
|---|---|
| Full, as the engine writes it | yes |
| None, or `{}` | no |
| `Title` only, or `Title` + times | no |
| Channel + times, with or without `Title` / `ProgramID`, but no `SeriesID` | no |
| `Title` + `SeriesID` (even with the channel, times and Record\* fields) | no |
| `ProgramID` only, `Title` + `ProgramID`, or `SeriesID` + `ProgramID` | no |
| `Title` + `SeriesID` + `ProgramID` | yes |
| Those three + the channel, times and Record\* fields | yes |
| Full, but a `.ts` file | no (ignored) |

### What the values can be (December 2026)

The engine checks that the three fields are there and are strings. It doesn't check what's in them:

| `SeriesID` / `ProgramID` (each with a `Title`) | Listed |
|---|---|
| `"0"` / `"0"`, or `"1"` / `"1"` | yes |
| `""` / `"manual-1"`, or `"CTEST"` / `""`, or `""` / `""` | yes |
| `0` / `0`, or `1` / `1` (JSON numbers) | no: `missing metadata` |
| `Title` `""`, with real IDs | yes, with a blank title |

**A SeriesID must always go with the same Title.** The list groups recordings by `SeriesID` and `Title`, but the episode list (`EpisodesURL`, `recorded_files.json?SeriesID=...`) goes by `SeriesID` only:

| Recordings | In the list |
|---|---|
| `SeriesID` `"5.1"`, the same `Title`, `ProgramID` `"1"`, `"2"`, `"3"` | one series, 3 episodes |
| `SeriesID` `"7.1"`, a different `Title` for each | two series, and both of their `EpisodesURL`s give only one of them. The other recording can't be opened, played or deleted |
| two recordings with `SeriesID` `""` and different `Title`s | the same: two series, one reachable |
| `SeriesID` `"510"`, the same `Title`, a different `EpisodeTitle` and `Synopsis` for each, `ProgramID` `"1"`, `"2"`, `"3"` | one series, 3 episodes, each with its own `EpisodeTitle` and `Synopsis`. One without `EpisodeTitle` is listed too |

The `"510"` recordings were also copied to a real engine (on a NAS): the HDHomeRun player showed one series, "Channel 5.1", with 3 episodes, and they played.

### IDs for recordings without guide data

The guide's IDs, from the 64 series on one engine:

- **Series:** `C`, then 6-8 digits, a 2-letter language (`EN`, `FR`, `PT`) and 4 characters from `0-9A-Z`. For example `C184299ENQ0KW`. 13-15 characters.
- **Movies:** `MV` and 12 digits, e.g. `MV000014260000`. The `ProgramID`s look like `EP000000212100`.

A recording without guide data can use:

- **`SeriesID`:** digits only, made from the channel (or the rule), e.g. `510` for channel 5.1. It can't be the same as a guide ID, as those start with `C` or `MV`. The minor needs a fixed width: `5.10` and `51.0` must not both become `510`.
- **`Title`:** fixed for that `SeriesID`, e.g. "Channel 5.1" or the rule's name.
- **`ProgramID`:** unique for each recording, e.g. a number that goes up.
- **`EpisodeTitle`, `Synopsis`:** what changes from one recording to the next.
- **The channel and times**, as above.

## Run the tests again

With the local test container running (`deploy/docker-compose.yml`, recordings in `deploy/rec`, engine on port 59090). Run these from the repo root, in Git Bash.

1. Get the start of a real recording from any engine to use as the base. 4 MB is plenty. Take the `PlayURL` from that engine's `recorded_files.json?SeriesID=...`:

   ```sh
   curl -s -r 0-4194303 -o base.mpg '<PlayURL>'
   ```

2. Copy the scripts and the base into the container:

   ```sh
   export MSYS_NO_PATHCONV=1      # Git Bash on Windows: leave the container paths alone
   docker cp tools/ts-metadata/tsmeta.php hdhrdvr:/tmp/
   docker cp tools/ts-metadata/tsmake.php hdhrdvr:/tmp/
   docker cp base.mpg hdhrdvr:/tmp/base.mpg
   docker exec hdhrdvr php85 /tmp/tsmeta.php /tmp/base.mpg
   ```

3. Make the test recordings in a new folder under the recordings:

   ```sh
   docker exec hdhrdvr mkdir -p /dvrrec/Tests
   docker exec hdhrdvr php85 /tmp/tsmake.php /tmp/base.mpg /dvrrec/Tests/none.mpg none
   docker exec hdhrdvr php85 /tmp/tsmake.php /tmp/base.mpg /dvrrec/Tests/min.mpg \
     '{"Title":"Test Min","SeriesID":"CTESTMIN","ProgramID":"manual-test-1"}'
   ```

4. **The engine rescans:**
   - when a new folder appears, or on a restart;
   - on Linux, also when a file is made or deleted in the folder (`touch`).
   
   On Docker Desktop, touching a file in a folder it already knows didn't start a rescan, so restart:

   ```sh
   docker restart hdhrdvr
   ```

5. Look at what it made of each file:
   - in the log, for `missing metadata` and `metadata update`: `grep Recorded: deploy/rec/$(date +%Y%m%d).log`
   - in the list: `curl -s http://localhost:59090/recorded_files.json`

Make each set of tests in a new folder (`Tests2`, `Tests3`, ...), so the engine scans it. Delete the folders when done.

To see them in the HDHomeRun player, copy a folder to a real engine's recordings. The player can't reach the engine in Docker Desktop, which is inside its VM.
