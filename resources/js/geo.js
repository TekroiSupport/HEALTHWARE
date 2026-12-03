/**
 * Read the phone's location for a check-in. GPS works without signal. Resolves to
 * {method: 'GPS', lat, lng, accuracy}; rejects with a message to show when there is no usable fix.
 */
export function readFix(maxAccuracy) {
    return new Promise((resolve, reject) => {
        if (!('geolocation' in navigator)) {
            reject(new Error('This browser cannot read the location.'));
            return;
        }
        navigator.geolocation.getCurrentPosition(
            (pos) => {
                const { latitude, longitude, accuracy } = pos.coords;
                if (accuracy > maxAccuracy) {
                    reject(new Error(`The location is only good to ${Math.round(accuracy).toLocaleString('en-IN')} m. Step outside or try again, or check in without it.`));
                    return;
                }
                resolve({ method: 'GPS', lat: latitude, lng: longitude, accuracy: Math.round(accuracy) });
            },
            (err) =>
                reject(
                    new Error(
                        err.code === 1
                            ? 'Location is not allowed for this site. Allow it in the browser settings, or check in without it.'
                            : 'The location could not be read. Try again, or check in without it.',
                    ),
                ),
            { enableHighAccuracy: true, timeout: 20000, maximumAge: 30000 },
        );
    });
}
