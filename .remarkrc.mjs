// Formats the website's .mdx pages. Prettier parses MDX with an older grammar
// than Astro does and rewrites Markdown inside <Tabs>/<Steps>/<Aside> blocks,
// changing what the page renders; remark-mdx parses it the way Astro does.
import remarkFrontmatter from 'remark-frontmatter'
import remarkGfm from 'remark-gfm'
import remarkMdx from 'remark-mdx'

export default {
	settings: {
		bullet: '-',
		emphasis: '_',
		strong: '*',
		rule: '-',
		fences: true,
		listItemIndent: 'one',
		incrementListMarker: true,
	},
	plugins: [remarkFrontmatter, remarkGfm, remarkMdx],
}
