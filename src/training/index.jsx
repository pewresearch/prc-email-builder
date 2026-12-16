/**
 * Email campaign first-visit training. PHP registers the module with
 * prc-wp-admin-training (`includes/class-training.php`), which loads this
 * script on the campaigns list and in the campaign editor, and gives it the
 * module session.
 */

/**
 * External Dependencies
 */
import { TrainingTour, mountTraining } from '@prc/training';

/**
 * Internal Dependencies
 */
import { campaignSteps } from './steps';

const MODULE_ID = 'prc-email-builder/campaign-first-visit';

const screens = window.prcEmailBuilderTraining?.screens;

if (screens?.list && screens?.editor) {
	mountTraining(
		MODULE_ID,
		<TrainingTour
			moduleId={MODULE_ID}
			steps={campaignSteps(screens)}
			showBack={false}
			allowPause={false}
		/>
	);
}
