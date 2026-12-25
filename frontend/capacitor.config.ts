import type { CapacitorConfig } from '@capacitor/cli';

const config: CapacitorConfig = {
  appId: 'np.com.packrscourier.accounting',
  appName: 'Packrs Accounting',
  // The standalone bundle emitted by `npm run build:mobile` (vite --mode mobile).
  webDir: 'dist',
  ios: {
    // Keep the page clear of the clock and the line at the bottom.
    contentInset: 'always',
    backgroundColor: '#ffffff',
    // The iPhone's tracking is in the app itself (RiderTracker.swift). Neither
    // geolocation package in package.json is used from the pages.
    includePlugins: [],
  },
};

export default config;
