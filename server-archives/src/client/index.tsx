import './styles.css';
import { definePterodactylExtension } from '@pterodactyl/sdk';

export default definePterodactylExtension({
    setup({ screens }) {
        screens.register('catalog', () => import('./Catalog'));
        screens.register('archives', () => import('./Server'));
    },
});
