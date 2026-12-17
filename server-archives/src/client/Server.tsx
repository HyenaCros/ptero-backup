import { ServerContentBlock, useCurrentServerUuid, useServerPermission } from '@pterodactyl/sdk';
import Catalog from './View';

export default function Server() {
    const uuid = useCurrentServerUuid();
    const create = useServerPermission('ext.server-archives.create');
    return (
        <ServerContentBlock title="Archives">
            {uuid && <Catalog source={uuid} create={create} />}
        </ServerContentBlock>
    );
}
