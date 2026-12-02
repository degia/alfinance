import type { VariantProps } from "class-variance-authority"
import { cva } from "class-variance-authority"

export { default as Button } from "./Button.vue"

export const buttonVariants = cva(
  // `active:scale-[0.98]` memberi rasa "tertekan" yang melengkapi shadow
  // inset di tiap varian; durasinya ikut `neu-interactive`, bukan literal.
  "inline-flex items-center justify-center gap-2 whitespace-nowrap rounded-md text-sm font-medium transition-all neu-interactive active:scale-[0.98] disabled:pointer-events-none disabled:opacity-50 [&_svg]:pointer-events-none [&_svg:not([class*='size-'])]:size-4 shrink-0 [&_svg]:shrink-0 outline-none focus-visible:border-ring focus-visible:ring-ring/50 focus-visible:ring-[3px] aria-invalid:ring-destructive/20 dark:aria-invalid:ring-destructive/40 aria-invalid:border-destructive",
  {
    variants: {
      variant: {
        default:
          "bg-primary text-primary-foreground shadow-neu-primary hover:bg-primary/90 active:shadow-neu-pressed-sm",
        destructive:
          "bg-destructive-solid text-destructive-foreground shadow-neu-primary hover:bg-destructive-solid/90 focus-visible:ring-destructive/20 dark:focus-visible:ring-destructive/40 active:shadow-neu-pressed-sm",
        outline:
          "border border-border/60 bg-background shadow-neu-flat-sm hover:bg-secondary hover:text-secondary-foreground active:shadow-neu-pressed-sm",
        secondary:
          "bg-secondary text-secondary-foreground shadow-neu-flat-sm hover:bg-secondary/80 active:shadow-neu-pressed-sm",
        ghost:
          "hover:bg-secondary hover:text-secondary-foreground active:shadow-neu-pressed-sm",
        accent:
          "bg-accent text-accent-foreground shadow-neu-accent hover:bg-accent/90 active:shadow-neu-pressed-sm",
        link: "text-primary underline-offset-4 hover:underline",
      },
      size: {
        "default": "h-9 px-4 py-2 has-[>svg]:px-3",
        "sm": "h-8 rounded-md gap-1.5 px-3 has-[>svg]:px-2.5",
        "lg": "h-10 rounded-md px-6 has-[>svg]:px-4",
        "icon": "size-9",
        "icon-sm": "size-8",
        "icon-lg": "size-10",
      },
    },
    defaultVariants: {
      variant: "default",
      size: "default",
    },
  },
)
export type ButtonVariants = VariantProps<typeof buttonVariants>
