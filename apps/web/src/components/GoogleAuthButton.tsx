import { Button } from "@mantine/core";
import { notifications } from "@mantine/notifications";
import { useState } from "react";
import { FaGoogle } from "react-icons/fa";
import { signInWithGoogle } from "../lib/auth";

export default function GoogleAuthButton({ disabled }: { disabled?: boolean }) {
	const [redirecting, setRedirecting] = useState(false);

	async function continueWithGoogle() {
		setRedirecting(true);
		try {
			await signInWithGoogle();
		} catch (error) {
			setRedirecting(false);
			notifications.show({
				title: "Google sign-in failed",
				message: error instanceof Error ? error.message : "Please try again.",
				color: "red",
			});
		}
	}

	return (
		<Button
			type="button"
			variant="default"
			fullWidth
			disabled={disabled}
			loading={redirecting}
			onClick={continueWithGoogle}
			leftSection={<FaGoogle />}
		>
			Continue with Google
		</Button>
	);
}
