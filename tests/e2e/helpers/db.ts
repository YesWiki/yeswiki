import { execFileSync } from 'child_process'
import { fileURLToPath } from 'url'

/** The script lives next to this file, wherever the checkout is. */
const RESET = fileURLToPath(new URL('../reset.sh', import.meta.url))

/** Installs a fresh wiki; a spec whose wiki calls itself needs two `workers`, one to ask and one to answer. */
export const resetEnv = ({ onboarded = true, workers = 1 } = {}) => {
  execFileSync('bash', [RESET], {
    stdio: 'inherit',
    env: {
      ...process.env,
      YESWIKI_TEST_ONBOARDED: onboarded ? '1' : '0',
      YESWIKI_TEST_WORKERS: `${workers}`,
    },
  })
}
