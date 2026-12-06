import Markdown from "react-markdown";
import remarkBreaks from "remark-breaks";
import remarkGfm from "remark-gfm";
import "./CardText.css";

export default function CardText({ text }: { text: string }) {
	return (
		<div className="sp-text">
			<Markdown remarkPlugins={[remarkGfm, remarkBreaks]}>{text}</Markdown>
		</div>
	);
}
