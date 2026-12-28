/** Stands in for src/lib/api.ts, so the app's own pages talk to the made-up server. */
import { server } from './server';
export const isTokenMode = false;
export const API_BASE = '';
export default server;
