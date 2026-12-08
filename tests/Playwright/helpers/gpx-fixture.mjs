import fs from 'node:fs';

/**
 * Write a synthetic GPX file with one track of exactly `points` positions and
 * return its path.
 *
 * The coordinates are generated, not recorded: a zigzag north from a fixed
 * start, so the line never crosses itself and the same count always yields
 * the same file.
 */
export function schrijfGpxMetPunten(testInfo, points) {
    const positions = [];
    for (let i = 0; i < points; i++) {
        const lat = (50.8 + (0.05 * i) / points).toFixed(6);
        const lon = (5.6 + (i % 2) * 0.0005).toFixed(6);
        positions.push(`<trkpt lat="${lat}" lon="${lon}"/>`);
    }

    const file = testInfo.outputPath(`route-${points}-points.gpx`);
    fs.writeFileSync(
        file,
        '<?xml version="1.0" encoding="UTF-8"?>\n'
            + '<gpx version="1.1" creator="Fixture" xmlns="http://www.topografix.com/GPX/1/1">'
            + `<trk><name>Synthetic route</name><trkseg>${positions.join('')}</trkseg></trk></gpx>\n`,
    );

    return file;
}

/**
 * Write a realistic recorded route as a GPX file and return its path: one
 * position per second at cycling pace, a smoothly changing heading and a
 * little GPS noise on every position. Deterministic per seed.
 *
 * Positions are written without elevation and time, which keeps a route of
 * 50,000 positions under 2 MB.
 */
export function schrijfRealistischeGpx(testInfo, points, seed = 1) {
    // mulberry32: a small seeded generator, so the same seed gives the same file.
    let state = seed >>> 0;
    const random = () => {
        state = (state + 0x6D2B79F5) >>> 0;
        let t = state;
        t = Math.imul(t ^ (t >>> 15), t | 1);
        t ^= t + Math.imul(t ^ (t >>> 7), t | 61);

        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
    const gauss = (sigma) => sigma * Math.sqrt(-2 * Math.log(Math.max(random(), 1e-12))) * Math.cos(2 * Math.PI * random());

    let lat = 50.85;
    let lon = 5.69;
    let heading = 0.3;
    let turn = 0;
    const positions = [];
    for (let i = 0; i < points; i++) {
        turn = 0.97 * turn + gauss(0.004);
        heading += turn;
        // Steer back gently so the route stays within a box of ~40 km.
        const dLat = 50.85 - lat;
        const dLon = 5.69 - lon;
        if (Math.abs(dLat) > 0.15 || Math.abs(dLon) > 0.25) {
            const target = Math.atan2(dLat, dLon * Math.cos(lat * Math.PI / 180));
            heading += 0.02 * Math.sin(target - heading);
        }
        const step = 4 * (0.9 + 0.2 * random());
        lat += step * Math.sin(heading) / 111320;
        lon += step * Math.cos(heading) / (111320 * Math.cos(lat * Math.PI / 180));
        const noisyLat = lat + gauss(1.2) / 111320;
        const noisyLon = lon + gauss(1.2) / (111320 * Math.cos(lat * Math.PI / 180));
        positions.push(`<trkpt lat="${noisyLat.toFixed(6)}" lon="${noisyLon.toFixed(6)}"/>`);
    }

    const file = testInfo.outputPath(`route-${points}-recorded.gpx`);
    fs.writeFileSync(
        file,
        '<?xml version="1.0" encoding="UTF-8"?>\n'
            + '<gpx version="1.1" creator="Fixture" xmlns="http://www.topografix.com/GPX/1/1">'
            + `<trk><name>Synthetic recorded route</name><trkseg>${positions.join('')}</trkseg></trk></gpx>\n`,
    );

    return file;
}

/**
 * Write a GPX file with `segments` track segments of `points` positions each,
 * side by side, and return its path.
 */
export function schrijfGpxMetSegmenten(testInfo, segments, points) {
    let tracks = '';
    for (let segment = 0; segment < segments; segment++) {
        const positions = [];
        for (let i = 0; i < points; i++) {
            positions.push(`<trkpt lat="${(50.85 + 0.001 * segment).toFixed(6)}" lon="${(5.69 + 0.0001 * i).toFixed(6)}"/>`);
        }
        tracks += `<trkseg>${positions.join('')}</trkseg>`;
    }

    const file = testInfo.outputPath(`route-${segments}x${points}.gpx`);
    fs.writeFileSync(
        file,
        '<?xml version="1.0" encoding="UTF-8"?>\n'
            + '<gpx version="1.1" creator="Fixture" xmlns="http://www.topografix.com/GPX/1/1">'
            + `<trk><name>Synthetic segments</name>${tracks}</trk></gpx>\n`,
    );

    return file;
}
