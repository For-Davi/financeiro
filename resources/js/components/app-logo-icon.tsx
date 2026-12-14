import { Wallet } from 'lucide-react';
import type { ComponentProps } from 'react';

export default function AppLogoIcon(props: ComponentProps<typeof Wallet>) {
    return <Wallet {...props} />;
}
