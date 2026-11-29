import AppearanceTabs from '@/components/molecules/appearance-tabs';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';

export function AppearanceCard() {
    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-lg font-semibold">Tema</CardTitle>
                <CardDescription>Perbarui pengaturan tampilan akun Anda.</CardDescription>
            </CardHeader>
            <CardContent>
                <AppearanceTabs />
            </CardContent>
        </Card>
    );
}

export default AppearanceCard;
