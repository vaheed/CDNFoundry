import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const repository = resolve(dirname(fileURLToPath(import.meta.url)), '../../..');

export const documentationPublicDirectory = resolve(repository, 'docs/public');
export const documentationCaptureDirectory = process.env.CDNF_BROWSER_UPDATE_DOCS === '1'
    ? resolve(documentationPublicDirectory, 'screenshots')
    : resolve(repository, 'tests/browser/review/documentation');
