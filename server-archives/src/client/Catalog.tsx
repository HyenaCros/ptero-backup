import { PageContentBlock } from '@pterodactyl/sdk';
import Catalog from './View';

export default function Admin() {
    return (
        <PageContentBlock title="Server Archives">
            <Catalog create />
        </PageContentBlock>
    );
}
