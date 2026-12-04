import {
	Alert,
	Button,
	FileInput,
	Group,
	Loader,
	Modal,
	Progress,
	SegmentedControl,
	Stack,
	Text,
	Textarea,
	TextInput,
} from "@mantine/core";
import { useMutation, useQuery } from "@tanstack/react-query";
import { FileUp } from "lucide-react";
import { type FormEvent, useEffect, useRef, useState } from "react";
import { generateFlashcards, loadImportJob } from "../lib/api-lib";
import type { JobStatus } from "../lib/generated/api-generated";

type GenerateFlashcardsModalProps = {
	opened: boolean;
	onClose: () => void;
	onGenerated: (setId: number) => void;
};

type Source = "file" | "notes";

/** Must match ExtractStudyMaterial::MAX_CHARACTERS and the request's upload limit. */
const MAX_NOTES_LENGTH = 48000;
const MAX_FILE_BYTES = 20 * 1024 * 1024;
const ACCEPTED_FILES = ".pdf,.pptx,.txt,.md";

const isFinished = (job?: JobStatus) =>
	job?.status === "completed" || job?.status === "failed";
const stages: Record<string, string> = {
	generating_cards: "Generating flashcards…",
	saving_deck: "Saving your private set…",
	completed: "Generation complete!",
};

export default function GenerateFlashcardsModal({
	opened,
	onClose,
	onGenerated,
}: GenerateFlashcardsModalProps) {
	const [source, setSource] = useState<Source>("file");
	const [file, setFile] = useState<File | null>(null);
	const [notes, setNotes] = useState("");
	const [name, setName] = useState("");
	const [inputError, setInputError] = useState<string | null>(null);
	const completedJob = useRef<number | null>(null);
	const startGeneration = useMutation({
		mutationFn: generateFlashcards,
		retry: false,
	});
	const initialJob = startGeneration.data;
	const status = useQuery({
		queryKey: ["flashcard-generation-job", initialJob?.id],
		queryFn: ({ signal }) => loadImportJob(initialJob!.id, signal),
		initialData: initialJob,
		enabled: opened && !!initialJob && !isFinished(initialJob),
		refetchInterval: (query) =>
			isFinished(query.state.data) || query.state.status === "error"
				? false
				: 2000,
		refetchOnWindowFocus: false,
		retry: 2,
	});
	const job = status.data ?? initialJob;
	const generating = startGeneration.isPending || (!!job && !isFinished(job));
	const locked = generating || job?.status === "completed";
	const progress = job?.progress;
	const error =
		startGeneration.error?.message ??
		(status.isError ? status.error.message : null) ??
		(job?.status === "failed"
			? job.error_message || "Flashcard generation failed. Please try again."
			: null);

	useEffect(() => {
		if (
			job?.status === "completed" &&
			job.deck_id !== null &&
			completedJob.current !== job.id
		) {
			completedJob.current = job.id;
			onGenerated(job.deck_id);
		}
	}, [job, onGenerated]);

	const submit = (event: FormEvent) => {
		event.preventDefault();
		if (locked) return;
		if (source === "file") {
			if (!file) return setInputError("Choose a file to upload.");
			if (file.size > MAX_FILE_BYTES)
				return setInputError("Files can be at most 20 MB.");
			setInputError(null);
			return startGeneration.mutate({ file, name });
		}
		if (!notes.trim()) return setInputError("Paste your notes.");
		setInputError(null);
		startGeneration.mutate({ notes, name });
	};

	return (
		<Modal
			opened={opened}
			onClose={onClose}
			title="Generate flashcards with AI"
			size="lg"
			centered
			closeButtonProps={{ "aria-label": "Close AI flashcard generation" }}
		>
			<form onSubmit={submit} noValidate>
				<Stack>
					<Text size="sm" c="dimmed">
						Upload lecture slides or paste your notes. AI will turn them into a
						new private flashcard set that opens when it is ready. Review the
						generated cards for accuracy.
					</Text>
					<SegmentedControl
						value={source}
						disabled={locked}
						onChange={(value) => {
							setSource(value as Source);
							setInputError(null);
						}}
						data={[
							{ value: "file", label: "Upload slides" },
							{ value: "notes", label: "Paste notes" },
						]}
						aria-label="Material source"
					/>
					{source === "file" ? (
						<FileInput
							data-autofocus
							label="Lecture slides or notes"
							description="PDF, PowerPoint (.pptx), text, or Markdown, up to 20 MB"
							placeholder="Choose a file"
							accept={ACCEPTED_FILES}
							leftSection={<FileUp size={16} aria-hidden="true" />}
							value={file}
							onChange={(value) => {
								setFile(value);
								setInputError(null);
							}}
							disabled={locked}
							error={inputError}
							clearable
							required
						/>
					) : (
						<Textarea
							data-autofocus
							label="Notes"
							placeholder="Paste lecture notes here…"
							autosize
							minRows={6}
							maxRows={14}
							value={notes}
							onChange={(event) => {
								setNotes(event.currentTarget.value);
								setInputError(null);
							}}
							disabled={locked}
							error={inputError}
							description={`${notes.length.toLocaleString()} / ${MAX_NOTES_LENGTH.toLocaleString()} characters`}
							maxLength={MAX_NOTES_LENGTH}
							required
						/>
					)}
					<TextInput
						label="Set name"
						description="Optional. Leave blank to let AI name the set."
						value={name}
						onChange={(event) => setName(event.currentTarget.value)}
						disabled={locked}
						maxLength={255}
					/>
					{(startGeneration.isPending || job) && (
						<Stack gap="xs" role="status" aria-live="polite">
							<Group gap="xs">
								{generating && !status.isError && (
									<Loader size="xs" aria-hidden="true" />
								)}
								<Text size="sm">
									{startGeneration.isPending
										? "Reading your material…"
										: job?.status === "failed"
											? "Generation failed."
											: job?.status === "completed"
												? "Generation complete!"
												: job?.status === "queued"
													? "Waiting for the AI…"
													: (stages[progress?.stage ?? ""] ??
														"Generating flashcards…")}
								</Text>
							</Group>
							{progress?.generated_cards !== undefined && (
								<Text size="sm" c="dimmed">
									{progress.generated_cards} cards generated
									{progress.total_chunks != null && progress.total_chunks > 1
										? ` · part ${Math.min(
												(progress.processed_chunks ?? 0) + 1,
												progress.total_chunks,
											)} of ${progress.total_chunks}`
										: ""}
								</Text>
							)}
							{progress?.stage === "generating_cards" &&
								progress.total_chunks != null &&
								progress.total_chunks > 1 && (
									<Progress
										value={Math.min(
											100,
											(100 * (progress.processed_chunks ?? 0)) /
												progress.total_chunks,
										)}
										aria-label="Material processed"
									/>
								)}
							{generating && (
								<Text size="xs" c="dimmed">
									This can take a few minutes. Generation continues if you close
									this dialog. Reopen it to check progress.
								</Text>
							)}
						</Stack>
					)}
					{error && (
						<Alert color="red" role="alert">
							{error}
						</Alert>
					)}
					{job?.status === "completed" && job.deck_id === null && (
						<Alert color="red" role="alert">
							Generation completed without a set link. Check your sets before
							trying again.
						</Alert>
					)}
					<Group justify="flex-end">
						<Button type="button" variant="default" onClick={onClose}>
							Close
						</Button>
						{status.isError && generating ? (
							<Button
								type="button"
								loading={status.isFetching}
								onClick={() => void status.refetch()}
							>
								Retry status check
							</Button>
						) : (
							<Button
								type="submit"
								loading={generating}
								disabled={job?.status === "completed"}
							>
								{job?.status === "failed" ? "Try again" : "Generate set"}
							</Button>
						)}
					</Group>
				</Stack>
			</form>
		</Modal>
	);
}
