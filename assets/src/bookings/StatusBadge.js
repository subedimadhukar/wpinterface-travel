/**
 * Coloured status label.
 *
 * @param {Object} props
 * @param {string} props.status Status key (booking or payment status).
 * @param {string} props.label  Label.
 */
import { Pill } from '../components/ui';

export default function StatusBadge( { status, label } ) {
	return <Pill status={ status }>{ label }</Pill>;
}
